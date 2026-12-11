<?php

use skeeks\cms\shop\models\ShopDocument;
use yii\db\Migration;

/**
 * Договоры в CRM, шаг Д1-14: журнал изменений документа (`cms_log`, записи «Создание» и
 * «Изменение данных») хранил данные документа целиком — с номером и датой основания-
 * договора, перечнем договоров, строкой накладной, а с шага Д1-13 и со служебными id
 * источников. Запись читают лента документа и API журнала, и проверки доступа к договору
 * там нет. Новые записи основание-договор не хранят (ShopDocument::documentDataForLog());
 * здесь оно убирается из накопленных.
 *
 * Меняется только поле `document_data` внутри данных записи — прежнее и новое значение;
 * остальные поля записи и сама запись остаются. Вид основания («Договор») остаётся, номер,
 * дата, перечень и строка накладной убираются; основание-счёт не трогается. Повтор ничего
 * не меняет. Отката нет: убранные реквизиты остаются в самих документах.
 */
class m261211_190000__update_cms_log__document_basis extends Migration
{
    public function safeUp()
    {
        $code = (new ShopDocument())->skeeksModelCode;
        $changed = 0;
        $query = (new \yii\db\Query())->from('{{%cms_log}}')->select(['id', 'data'])
            ->andWhere(['or', ['model_code' => $code], ['sub_model_code' => $code]])
            ->andWhere(['like', 'data', 'document_data'])->orderBy(['id' => SORT_ASC]);
        foreach ($query->each(200, $this->db) as $row) {
            $data = json_decode((string)$row['data'], true);
            if (!is_array($data) || !isset($data['document_data']) || !is_array($data['document_data'])) {
                continue;
            }
            $entry = $data['document_data'];
            foreach (['value', 'as_text', 'old_value', 'old_as_text'] as $key) {
                if (array_key_exists($key, $entry)) {
                    $entry[$key] = ShopDocument::documentDataForLog($entry[$key]);
                }
            }
            if ($entry === $data['document_data']) {
                continue;
            }
            $data['document_data'] = $entry;
            $this->db->createCommand()->update('{{%cms_log}}', ['data' => json_encode($data, JSON_UNESCAPED_UNICODE)], ['id' => (int)$row['id']])->execute();
            $changed++;
        }
        if (!$this->compact) {
            echo "    > cms_log: записей журнала документов без основания-договора теперь — ".$changed."\n";
        }
    }

    public function safeDown()
    {
        return true;
    }
}
