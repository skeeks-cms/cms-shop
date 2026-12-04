<?php
/**
 * @link https://cms.skeeks.com/
 * @copyright Copyright (c) 2010 SkeekS
 * @license https://cms.skeeks.com/license/
 * @author Semenov Alexander <semenov@skeeks.com>
 */

namespace skeeks\cms\shop\models;

use skeeks\cms\behaviors\CmsLogBehavior;
use skeeks\cms\behaviors\RelationalBehavior;
use skeeks\cms\models\behaviors\HasJsonFieldsBehavior;
use skeeks\cms\models\behaviors\traits\HasLogTrait;
use skeeks\cms\models\CmsCompany;
use skeeks\cms\models\CmsContractor;
use skeeks\cms\models\CmsContractorBank;
use skeeks\cms\models\CmsDeal;
use skeeks\cms\models\CmsDeal2payment;
use skeeks\cms\models\CmsUser;
use skeeks\cms\money\models\MoneyCurrency;
use skeeks\cms\money\Money;
use skeeks\cms\shop\models\queries\ShopPaymentQuery;
use skeeks\cms\shop\payment\PaymentAllocator;
use Yii;
use yii\helpers\ArrayHelper;

/**
 * This is the model class for table "{{%shop_payment}}".
 *
 * @property int               $id
 * @property int               $created_by
 * @property int               $updated_by
 * @property int               $created_at
 * @property int               $updated_at
 *
 * @property integer           $cms_site_id
 * @property int|null          $cms_user_id Покупатель
 * @property int|null          $cms_company_id Компания
 * @property int|null          $sender_contractor_id Контрагент отправитель
 * @property int|null          $receiver_contractor_id Контрагент получатель
 * @property int|null          $receiver_contractor_bank_id Банк получатель
 * @property int|null          $sender_contractor_bank_id Банк отправитель
 *
 * @property int               $shop_order_id Заказ
 * @property int               $shop_check_id Чек
 * @property int|null          $shop_pay_system_id Платежная система
 *
 * @property int               $is_debit Дебет? (иначе кредит)
 *
 * @property string            $amount
 * @property string|null       $allocated_amount Разнесено из платежа (null — платёж не разнесён суммами)
 * @property string            $currency_code
 *
 * @property string            $comment комментарий к платежу
 *
 * @property int|null          $shop_store_id оплата в магазине
 * @property int|null          $shop_cashebox_shift_id Смена
 * @property int|null          $shop_cashebox_id Касса
 *
 * @property string|null       $shop_store_payment_type тип оплаты в магазине
 * @property string            $external_name
 * @property string            $external_id
 * @property string            $external_data
 * @property string|null       $document_number Номер платежного документа
 * @property string|null       $document_date Дата платежного документа
 * @property int|null          $operation_at Дата и время операции во внешней системе
 * @property string|null       $external_status Статус операции во внешней системе
 *
 * //@property string            $t_name
 * //@property string            $t_id
 * //@property string            $t_data
 *
 * @property string            $shopStorePaymentTypeAsText
 * @property CmsUser           $cmsUser
 * @property ShopCheck         $shopCheck
 * @property ShopStore         $shopStore
 * @property ShopCashebox      $shopCashebox
 * @property ShopCasheboxShift $shopCasheboxShift
 * @property ShopBill[]        $shopBills
 * @property MoneyCurrency     $currencyCode
 * @property ShopBuyer         $shopBuyer
 * @property ShopOrder         $shopOrder
 * @property ShopPaySystem     $shopPaySystem
 * @property Money             $money
 * @property CmsSite           $cmsSite
 *
 * @property CmsCompany        $company
 * @property CmsContractor     $senderContractor
 * @property CmsContractor     $receiverContractor
 * @property CmsContractorBank $receiverContractorBank
 * @property CmsContractorBank $senderContractorBank
 *
 * @property ShopBill[]        $bills
 * @property CmsDeal[]         $deals
 * @property float|null        $freeAmount Неразнесённый остаток платежа (аванс)
 *
 */
class ShopPayment extends \skeeks\cms\base\ActiveRecord
{
    use HasLogTrait;

    const STORE_PAYMENT_TYPE_CASH = 'cash';
    const STORE_PAYMENT_TYPE_CARD = 'card';

    /**
     * {@inheritdoc}
     */
    public static function tableName()
    {
        return '{{%shop_payment}}';
    }

    /**
     * @return array
     */
    public function behaviors()
    {
        return array_merge(parent::behaviors(), [
            RelationalBehavior::class => [
                'class' => RelationalBehavior::class,
                'relationNames' => [
                    'deals',
                    'bills',
                ],
            ],
            HasJsonFieldsBehavior::class => [
                'class'  => HasJsonFieldsBehavior::class,
                'fields' => ['external_data'],
            ],
            CmsLogBehavior::class     => [
                'class' => CmsLogBehavior::class,
                'relation_map' => [
                    'shop_pay_system_id' => 'shopPaySystem',
                ],
            ],
        ]);
    }

    public function init()
    {
        $this->on(static::EVENT_AFTER_FIND, function () {
            $this->amount = (float)$this->amount;
        });

        $this->on(static::EVENT_BEFORE_UPDATE, [$this, "_beforeUpdate"]);
        $this->on(static::EVENT_AFTER_UPDATE, [$this, "_afterSave"]);
        $this->on(static::EVENT_AFTER_INSERT, [$this, "_afterSave"]);
        $this->on(static::EVENT_BEFORE_DELETE, [$this, "_beforeDelete"]);
        $this->on(static::EVENT_AFTER_DELETE, [$this, "_afterDelete"]);

        return parent::init();
    }

    /**
     * @var array строки связей со счетами до сохранения: RelationalBehavior при
     *            смене счетов пересоздаёт их, суммы разноски восстанавливаются
     */
    private $_allocationSnapshot = [];

    public function _beforeUpdate()
    {
        if (!PaymentAllocator::isReady()) {
            $this->_allocationSnapshot = [];
            return;
        }
        $this->_allocationSnapshot = ShopBill2payment::find()
            ->select(['shop_bill_id', 'amount', 'source', 'created_by', 'created_at', 'updated_by', 'updated_at'])
            ->andWhere(['shop_payment_id' => $this->id])
            ->indexBy('shop_bill_id')
            ->asArray()
            ->all();
    }

    /**
     * Счета платежа пересчитывает служба разноски: новые связи получают суммы,
     * старые связи без сумм работают как раньше (весь платёж в каждый счёт),
     * отвязанные счета могут стать неоплаченными.
     */
    public function _afterSave()
    {
        $behavior = $this->getBehavior(RelationalBehavior::class);
        $oldRelations = $behavior ? $behavior->getOldRelations() : [];
        $oldBillIds = array_key_exists('bills', $oldRelations) ? ArrayHelper::getColumn((array)$oldRelations['bills'], 'id') : null;

        $snapshot = $this->_allocationSnapshot;
        $this->_allocationSnapshot = [];

        (new PaymentAllocator())->afterPaymentSaved($this, $snapshot, $oldBillIds);
    }

    /**
     * @var int[] счета, привязанные к удаляемому платежу
     */
    private $_deletingBillIds = [];

    public function _beforeDelete()
    {
        $this->_deletingBillIds = ShopBill2payment::find()
            ->select('shop_bill_id')
            ->andWhere(['shop_payment_id' => $this->id])
            ->column();
    }

    public function _afterDelete()
    {
        (new PaymentAllocator())->afterPaymentDeleted($this->_deletingBillIds, $this->id);
        $this->_deletingBillIds = [];
    }

    /**
     * Валюту и направление платежа, уже разнесённого суммами по счетам, менять
     * нельзя: оплата счетов посчитана по прежним (П4б). Сначала отвязать счета.
     *
     * @param string $attribute
     */
    public function validateAllocationLocked($attribute)
    {
        if ($this->isNewRecord || !$this->isAttributeChanged($attribute) || !PaymentAllocator::isReady()) {
            return;
        }
        if ((string)$this->getOldAttribute($attribute) === (string)$this->{$attribute}) {
            return;
        }
        if (ShopBill2payment::find()->andWhere(['shop_payment_id' => $this->id])->andWhere(['>', 'amount', 0])->exists()) {
            $this->addError($attribute, $attribute === 'currency_code'
                ? 'Платёж уже разнесён по счетам — валюту менять нельзя. Сначала отвяжите счета.'
                : 'Платёж уже разнесён по счетам — направление менять нельзя. Сначала отвяжите счета.');
        }
    }

    /**
     * Неразнесённый остаток платежа (для входящего — аванс клиента); null —
     * платёж не разнесён суммами.
     *
     * @return float|null
     */
    public function getFreeAmount()
    {
        return PaymentAllocator::freeAmount($this);
    }

    /**
    /**
     * Compares amounts with the same two-decimal precision used to display and
     * settle payments. Bill discounts may leave fractions of a kopeck in the
     * database (for example 19999.643), while the bank can only transfer
     * 19999.64 RUB.
     *
     * @param int|float|string $paymentAmount
     * @param int|float|string $billAmount
     * @return bool
     */
    public static function isAmountEnoughForBill($paymentAmount, $billAmount)
    {
        return round((float)$paymentAmount, 2) >= round((float)$billAmount, 2);
    }

    static public function getShopStorePaymentTypes()
    {
        return [
            self::STORE_PAYMENT_TYPE_CASH => 'Наличные',
            self::STORE_PAYMENT_TYPE_CARD => 'Банковской картой',
        ];
    }

    public function getShopStorePaymentTypeAsText()
    {
        return (string)ArrayHelper::getValue(self::getShopStorePaymentTypes(), $this->shop_store_payment_type);
    }


    /**
     * The client of the payment, when an employee writes it (skeeks/cms CrmAccess::validateLeadLink(),
     * audit F1): the client must be available to him; on «Свои сделки» — within his own open deal.
     * A payment is tied to a deal through its bill.
     */
    /**
     * Платёж загружен из внешней системы (банковская выписка, платёжный шлюз).
     *
     * @return bool
     */
    public function getIsExternal()
    {
        return !$this->isNewRecord && trim((string)$this->external_id) !== '';
    }

    /**
     * Поля, которые у платежа из внешней системы приходят оттуда и не правятся
     * людьми (форма, API): сумма, направление, назначение, платёжный документ,
     * стороны и реквизиты. Стороны и документ блокируются, только когда уже
     * заполнены — если банк их не прислал, сотрудник может указать сам.
     * Код загрузки выписки пишет эти поля прямым присваиванием и не ограничен.
     * Компания, клиент, счета и услуги остаются доступны для разбора.
     *
     * @return string[]
     */
    public function externalLockedAttributes()
    {
        if (!$this->getIsExternal()) {
            return [];
        }

        $locked = [
            'amount',
            'currency_code',
            'is_debit',
            'comment',
            'shop_pay_system_id',
            'external_name',
            'external_id',
            'external_data',
        ];

        $ifFilled = [
            'document_number',
            'document_date',
            'operation_at',
            'external_status',
            'sender_contractor_id',
            'sender_contractor_bank_id',
            'receiver_contractor_id',
            'receiver_contractor_bank_id',
        ];
        foreach ($ifFilled as $attribute) {
            if ($this->hasAttribute($attribute) && (string)$this->getOldAttribute($attribute) !== '') {
                $locked[] = $attribute;
            }
        }

        return $locked;
    }

    /**
     * {@inheritdoc}
     */
    public function safeAttributes()
    {
        $safe = parent::safeAttributes();
        $locked = $this->externalLockedAttributes();

        return $locked ? array_values(array_diff($safe, $locked)) : $safe;
    }

    /**
     * Связь bills/deals присвоена явно (форма, API, подсказка) — RelationalBehavior
     * запомнил её прежнее состояние. Не загружает саму связь.
     *
     * @param string $attribute
     * @return bool
     */
    /**
     * К платежу, разнесённому по старым правилам (связи без сумм — «весь платёж в
     * каждый счёт»), новый счёт через форму или API не добавляется: старые связи
     * засчитали бы платёж в новый счёт целиком ещё раз. Сначала суммы — «Разнести».
     * Убрать счёт или сохранить прежний список можно.
     *
     * @param string $attribute
     */
    public function validateLegacyBillsAdded($attribute)
    {
        if ($this->isNewRecord || !PaymentAllocator::isReady() || !PaymentAllocator::isLegacyPayment($this)) {
            return;
        }
        $old = array_map('intval', ShopBill2payment::find()->select('shop_bill_id')->andWhere(['shop_payment_id' => $this->id])->column());
        $new = array_map('intval', ArrayHelper::getColumn((array)$this->bills, 'id'));
        if (array_diff($new, $old)) {
            $this->addError($attribute, 'Платёж разнесён по старым правилам (весь платёж в каждый счёт). Чтобы добавить счёт, укажите суммы в карточке платежа — «Разнесение по счетам».');
        }
    }

    public function isLinkAssigned($attribute)
    {
        $behavior = $this->getBehavior(RelationalBehavior::class);

        return $behavior && array_key_exists($attribute, (array)$behavior->getOldRelations());
    }

    /**
     * Newly linked bills / services (form, API, suggestion) must belong to the
     * payment's payer (PaymentBillSuggestion::payerCondition()) and, for a signed-in
     * employee, be visible to him (forManager()). Links that already existed are
     * not re-checked; console code without a user is limited by the payer only.
     *
     * @param string $attribute bills|deals
     */
    public function validateLinkedRecords($attribute)
    {
        if (!$this->isLinkAssigned($attribute)) {
            return;
        }
        $oldRelations = $this->getBehavior(RelationalBehavior::class)->getOldRelations();

        $oldIds = array_map('intval', ArrayHelper::getColumn((array)$oldRelations[$attribute], 'id', false));
        $newIds = array_map('intval', ArrayHelper::getColumn((array)$this->{$attribute}, 'id', false));
        $added = array_values(array_diff($newIds, $oldIds));
        if (!$added) {
            return;
        }

        $modelClass = $attribute === 'bills' ? ShopBill::class : CmsDeal::class;
        $what = $attribute === 'bills' ? 'Счёт' : 'Услуга';
        $table = $modelClass::tableName();

        $payer = \skeeks\cms\shop\payment\PaymentBillSuggestion::payerCondition($this, $table);
        if (!$payer) {
            $this->addError($attribute, 'Сначала укажите компанию или клиента платежа.');
            return;
        }

        $query = $modelClass::find()->andWhere([$table.'.id' => $added])->andWhere($payer);
        if (\Yii::$app instanceof \yii\web\Application && \Yii::$app->has('user') && !\Yii::$app->user->isGuest) {
            $query->forManager();
        }
        $found = array_map('intval', $query->select($table.'.id')->column());

        foreach (array_diff($added, $found) as $id) {
            $this->addError($attribute, $what.' №'.$id.' не относится к плательщику этого платежа или недоступен вам.');
        }
    }

    public function validateClient($attribute)
    {
        $access = '\skeeks\cms\crm\CrmAccess';
        if (method_exists($access, 'validateLeadLink')) {
            $access::instance()->validateLeadLink($this, $attribute);
        }
    }

    /**
     * {@inheritdoc}
     */
    public function rules()
    {
        $rules = [
            [['cms_company_id'], 'validateClient', 'skipOnEmpty' => false],
            [
                [
                    'created_by',
                    'updated_by',
                    'created_at',
                    'updated_at',
                    'cms_user_id',
                    'shop_order_id',
                    'shop_check_id',
                    'shop_pay_system_id',
                    'is_debit',
                    'shop_store_id',
                    'shop_cashebox_shift_id',
                    'shop_cashebox_id',
                ],
                'integer',
            ],

            [
                [
                    'cms_company_id',
                    'sender_contractor_id',
                    'receiver_contractor_id',
                    'receiver_contractor_bank_id',
                    'sender_contractor_bank_id',
                ],
                'integer',
            ],
            [['cms_company_id'], 'default', 'value' => null],
            [['currency_code', 'is_debit'], 'validateAllocationLocked'],

            [['shop_store_payment_type'], 'string'],
            //[['shop_order_id'], 'required'],
            [['cms_site_id'], 'integer'],

            [['deals'], 'safe'],
            [['bills'], 'safe'],
            // Только при явном присваивании связи: чтение $this->bills/deals здесь
            // (в т.ч. проверкой skipOnEmpty) загрузило бы связь, и RelationalBehavior
            // пересоздал бы её строки при обычном сохранении.
            [['bills', 'deals'], 'validateLinkedRecords', 'skipOnEmpty' => false, 'when' => function (self $model, $attribute) {
                return $model->isLinkAssigned($attribute);
            }],
            [['bills'], 'validateLegacyBillsAdded', 'skipOnEmpty' => false, 'when' => function (self $model) {
                return $model->isLinkAssigned('bills');
            }],

            [['shop_store_id'], 'default', 'value' => null],
            [['shop_cashebox_shift_id'], 'default', 'value' => null],
            [['shop_cashebox_id'], 'default', 'value' => null],
            [['shop_store_payment_type'], 'default', 'value' => null],
            [['cms_user_id'], 'default', 'value' => null],
            [['cms_site_id'], 'default', 'value' => \Yii::$app->skeeks->site->id],


            // Russian keyboard: "4 373,99" from the API or a plain text input is 4373.99.
            [['amount'], 'filter', 'filter' => static function ($value) {
                return is_string($value) ? str_replace([',', ' ', "\u{00A0}"], ['.', '', ''], trim($value)) : $value;
            }],
            [['amount'], 'number'],
            [['external_data'], 'safe'],
            [['comment'], 'string'],
            [['currency_code'], 'string', 'max' => 3],
            [['external_name', 'external_id'], 'string', 'max' => 255],
            [['currency_code'], 'exist', 'skipOnError' => true, 'targetClass' => MoneyCurrency::class, 'targetAttribute' => ['currency_code' => 'code']],
            [['cms_user_id'], 'exist', 'skipOnError' => true, 'targetClass' => CmsUser::class, 'targetAttribute' => ['cms_user_id' => 'id']],
            [['shop_order_id'], 'exist', 'skipOnError' => true, 'targetClass' => ShopOrder::class, 'targetAttribute' => ['shop_order_id' => 'id']],
            [['shop_pay_system_id'], 'exist', 'skipOnError' => true, 'targetClass' => ShopPaySystem::class, 'targetAttribute' => ['shop_pay_system_id' => 'id']],

            /*[['t_name'], 'string'],
            [['t_id'], 'string'],
            [['t_data'], 'string'],*/
        ];

        if ($this->hasAttribute('document_number')) {
            $rules[] = [['document_number'], 'string', 'max' => 100];
            $rules[] = [['document_number'], 'default', 'value' => null];
        }
        if ($this->hasAttribute('document_date')) {
            $rules[] = [['document_date'], 'date', 'format' => 'php:Y-m-d'];
            $rules[] = [['document_date'], 'default', 'value' => null];
        }
        if ($this->hasAttribute('operation_at')) {
            $rules[] = [['operation_at'], 'integer'];
            $rules[] = [['operation_at'], 'default', 'value' => null];
        }
        if ($this->hasAttribute('external_status')) {
            $rules[] = [['external_status'], 'string', 'max' => 64];
            $rules[] = [['external_status'], 'default', 'value' => null];
        }

        return $rules;
    }

    /**
     * {@inheritdoc}
     */
    public function attributeLabels()
    {
        return ArrayHelper::merge(parent::attributeLabels(), [
            'created_at'                          => "Дата",
            'id'                          => Yii::t('skeeks/shop/app', 'ID'),
            'shop_store_id'               => Yii::t('skeeks/shop/app', 'Магазин'),
            'shop_cashebox_shift_id'      => Yii::t('skeeks/shop/app', 'Смена'),
            'shop_cashebox_id'            => Yii::t('skeeks/shop/app', 'Касса'),
            'shop_store_payment_type'     => Yii::t('skeeks/shop/app', 'Тип оплаты в магазине'),
            'cms_user_id'                 => "Клиент",
            'shop_order_id'               => Yii::t('skeeks/shop/app', 'Заказ'),
            'shop_check_id'               => Yii::t('skeeks/shop/app', 'Чек'),
            'shop_pay_system_id'          => Yii::t('skeeks/shop/app', 'Способ оплаты'),
            'is_debit'                    => Yii::t('skeeks/shop/app', 'Поступление?'),
            'amount'                      => Yii::t('skeeks/shop/app', 'Сумма'),
            'currency_code'               => Yii::t('skeeks/shop/app', 'Currency Code'),
            'comment'                     => Yii::t('skeeks/shop/app', 'Comment'),
            'external_name'               => Yii::t('skeeks/shop/app', 'Внешняя система'),
            'external_id'                 => Yii::t('skeeks/shop/app', 'Внешний ID'),
            'external_data'               => Yii::t('skeeks/shop/app', 'Данные из внешней системы'),
            'document_number'             => 'Номер платежного документа',
            'document_date'               => 'Дата платежного документа',
            'operation_at'                => 'Дата и время операции',
            'external_status'             => 'Статус во внешней системе',
            'cms_site_id'                 => \Yii::t('skeeks/shop/app', 'Site'),
            'cms_company_id'              => "Компания",
            'sender_contractor_id'        => "Отправитель",
            'receiver_contractor_id'      => "Получатель",
            'receiver_contractor_bank_id' => "Банк получатель",
            'sender_contractor_bank_id'   => "Банк отправитель",
            'deals'                       => "Услуги",
            'bills'                       => "Счета",
        ]);
    }

    /**
     * @return \yii\db\ActiveQuery
     */
    public function getCmsSite()
    {
        $class = \Yii::$app->skeeks->siteClass;
        return $this->hasOne($class, ['id' => 'cms_site_id']);
    }

    /**
     * @return \yii\db\ActiveQuery
     */
    public function getShopBills()
    {
        return $this->hasMany(ShopBill::class, ['shop_payment_id' => 'id']);
    }

    /**
     * @return \yii\db\ActiveQuery
     */
    public function getCurrencyCode()
    {
        return $this->hasOne(MoneyCurrency::class, ['code' => 'currency_code']);
    }

    /**
     * @return \yii\db\ActiveQuery
     */
    public function getShopStore()
    {
        return $this->hasOne(ShopStore::class, ['id' => 'shop_store_id']);
    }
    /**
     * @return \yii\db\ActiveQuery
     */
    public function getShopCheck()
    {
        return $this->hasOne(ShopCheck::class, ['id' => 'shop_check_id']);
    }

    /**
     * @return \yii\db\ActiveQuery
     */
    public function getShopCasheboxShift()
    {
        return $this->hasOne(ShopCasheboxShift::class, ['id' => 'shop_cashebox_shift_id']);
    }
    /**
     * @return \yii\db\ActiveQuery
     */
    public function getShopCashebox()
    {
        return $this->hasOne(ShopCashebox::class, ['id' => 'shop_cashebox_id']);
    }


    /**
     * @return \yii\db\ActiveQuery
     */
    public function getCmsUser()
    {
        $userClass = \Yii::$app->user->identityClass;
        return $this->hasOne($userClass, ['id' => 'cms_user_id']);
    }


    /**
     * @return \yii\db\ActiveQuery
     */
    public function getShopOrder()
    {
        return $this->hasOne(ShopOrder::class, ['id' => 'shop_order_id']);
    }

    /**
     * @return \yii\db\ActiveQuery
     */
    public function getShopPaySystem()
    {
        return $this->hasOne(ShopPaySystem::class, ['id' => 'shop_pay_system_id']);
    }


    /**
     * @return Money
     */
    public function getMoney()
    {
        return new Money($this->amount, (string)$this->currency_code);
    }

    /**
     * Returns the normalized payment document number.
     * Raw provider data is used only as a compatibility fallback.
     *
     * @return string
     */
    public function documentNumber()
    {
        $number = $this->hasAttribute('document_number')
            ? trim((string)$this->getAttribute('document_number'))
            : '';

        if ($number !== '') {
            return $number;
        }

        $externalData = (array)$this->external_data;
        foreach (['document_number', 'documentNumber', 'paymentOrderNumber'] as $key) {
            $number = trim((string)ArrayHelper::getValue($externalData, $key));
            if ($number !== '') {
                return $number;
            }
        }

        return (string)$this->id;
    }

    /**
     * Returns the payment document date in Y-m-d format.
     * Priority: normalized field, raw provider data, CRM creation timestamp.
     *
     * @return string
     */
    public function documentDate()
    {
        $value = $this->hasAttribute('document_date')
            ? $this->getAttribute('document_date')
            : null;
        $date = static::normalizeDocumentDateValue($value);
        if ($date !== '') {
            return $date;
        }

        $externalData = (array)$this->external_data;
        foreach (['document_date', 'documentDate', 'docDate', 'paymentOrderDate'] as $key) {
            $date = static::normalizeDocumentDateValue(ArrayHelper::getValue($externalData, $key));
            if ($date !== '') {
                return $date;
            }
        }

        return static::normalizeDocumentDateValue($this->created_at);
    }

    /**
     * Sets provider-independent payment document fields.
     * Empty values never erase already normalized data.
     *
     * @param mixed $documentNumber
     * @param mixed $documentDate
     * @param mixed $operationAt
     * @param mixed $externalStatus
     * @return $this
     */
    public function setPaymentDocumentData($documentNumber, $documentDate, $operationAt = null, $externalStatus = null)
    {
        $number = trim((string)$documentNumber);
        if ($number !== '' && $this->hasAttribute('document_number')) {
            $this->setAttribute('document_number', $number);
        }

        $date = static::normalizeDocumentDateValue($documentDate);
        if ($date !== '' && $this->hasAttribute('document_date')) {
            $this->setAttribute('document_date', $date);
        }

        $operationTimestamp = static::normalizeTimestampValue($operationAt);
        if ($operationTimestamp && $this->hasAttribute('operation_at')) {
            $this->setAttribute('operation_at', $operationTimestamp);
        }

        $status = trim((string)$externalStatus);
        if ($status !== '' && $this->hasAttribute('external_status')) {
            $this->setAttribute('external_status', $status);
        }

        return $this;
    }

    public static function normalizeDocumentDateValue($value)
    {
        $timestamp = static::normalizeTimestampValue($value);

        return $timestamp ? date('Y-m-d', $timestamp) : '';
    }

    public static function normalizeTimestampValue($value)
    {
        if ($value === null || trim((string)$value) === '') {
            return null;
        }

        if (is_numeric($value)) {
            $timestamp = (int)$value;
            if ($timestamp > 20000000000) {
                $timestamp = (int)floor($timestamp / 1000);
            }
        } else {
            $timestamp = strtotime((string)$value);
        }

        return $timestamp > 0 ? $timestamp : null;
    }


    /**
     * @return \yii\db\ActiveQuery
     */
    public function getBill2payments()
    {
        return $this->hasMany(ShopBill2payment::className(), ['shop_payment_id' => 'id']);
    }


    /**
     * @return \yii\db\ActiveQuery
     */
    public function getBills()
    {
        return $this->hasMany(ShopBill::class, ['id' => 'shop_bill_id'])
            ->viaTable(ShopBill2payment::tableName(), ['shop_payment_id' => 'id']);
    }

    /**
     * @return \yii\db\ActiveQuery
     */
    public function getCompany()
    {
        return $this->hasOne(CmsCompany::class, ['id' => 'cms_company_id']);
    }
    /**
     * @return \yii\db\ActiveQuery
     */
    public function getSenderContractor()
    {
        return $this->hasOne(CmsContractor::class, ['id' => 'sender_contractor_id']);
    }

    /**
     * @return \yii\db\ActiveQuery
     */
    public function getReceiverContractor()
    {
        return $this->hasOne(CmsContractor::class, ['id' => 'receiver_contractor_id']);
    }

    /**
     * @return \yii\db\ActiveQuery
     */
    public function getReceiverContractorBank()
    {
        return $this->hasOne(CmsContractorBank::class, ['id' => 'receiver_contractor_bank_id']);
    }

    /**
     * @return \yii\db\ActiveQuery
     */
    public function getSenderContractorBank()
    {
        return $this->hasOne(CmsContractorBank::class, ['id' => 'sender_contractor_bank_id']);
    }


    /**
     * @return \yii\db\ActiveQuery
     */
    public function getDeals()
    {
        return $this->hasMany(CmsDeal::class, ['id' => 'cms_deal_id'])
            ->viaTable(CmsDeal2payment::tableName(), ['shop_payment_id' => 'id']);
    }

    /**
     * @return ShopPaymentQuery|\skeeks\cms\query\CmsActiveQuery
     */
    public static function find()
    {
        return (new ShopPaymentQuery(get_called_class()));
    }

    public function asText()
    {
        return "Платеж №{$this->id} от ".\Yii::$app->formatter->asDate($this->created_at);
    }

}
