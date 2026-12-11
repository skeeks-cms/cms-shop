<?php

use skeeks\cms\shop\contract\BillContracts;
use skeeks\cms\shop\models\ShopDocument;
use yii\db\Migration;

/**
 * Договоры в CRM, шаг Д1-13: документ хранит договоры-источники записанного в нём
 * основания (служебный ключ `document_data.basis_source`), и доступ к номеру и дате
 * основания проверяется по ним, а не по нынешним счетам и услугам документа.
 *
 * Документам, записанным раньше, источник устанавливается здесь, пока их связи целы:
 * - основания-договора в документе нет (основание — счёт, пусто) — источников нет;
 * - каждая запись основания (номер и дата) нашла свой договор среди договоров счетов и
 *   услуг документа — эти договоры и есть источники;
 * - иначе (связь потеряна или ведёт к другому договору) источник не угадывается:
 *   документ остаётся без него, и основание такого документа в интерфейсе и API
 *   называется только администратору. Печать и XML от этого не зависят.
 *
 * Меняется только служебный ключ; повтор ничего не делает. Откат убирает ключ.
 */
class m261211_170000__update_shop_document__basis_source extends Migration
{
    public function safeUp()
    {
        $table = ShopDocument::tableName();
        $set = $unknown = 0;
        $query = ShopDocument::find()->andWhere(['or', ['document_data' => null], ['not like', 'document_data', '"'.BillContracts::SOURCE_KEY.'"']])->orderBy(['id' => SORT_ASC]);
        foreach ($query->each(100, $this->db) as $document) {
            $data = $document->document_data;
            $data = is_string($data) ? json_decode($data, true) : $data;
            $data = is_array($data) ? $data : [];
            if (isset($data[BillContracts::SOURCE_KEY])) {
                continue;
            }
            $stored = BillContracts::storedContractBasis($data);
            if ($stored['rows'] || $stored['text']) {
                $match = BillContracts::matchSource($stored, BillContracts::sourceCandidates($document));
                if (!$match['complete'] || !$match['ids']) {
                    $unknown++;
                    continue;
                }
                $source = BillContracts::sourceValue(BillContracts::SOURCE_KNOWN, $match['ids']);
            } else {
                $source = BillContracts::sourceValue(BillContracts::SOURCE_MANUAL);
            }
            $data[BillContracts::SOURCE_KEY] = $source;
            // Мимо save(): служебная запись — не правка документа сотрудником.
            $this->db->createCommand()->update($table, ['document_data' => json_encode($data, JSON_UNESCAPED_UNICODE)], ['id' => (int)$document->id])->execute();
            $set++;
        }
        if (!$this->compact) {
            echo "    > shop_document: источник основания записан — ".$set.", не установлен (основание-договор без совпавшего договора) — ".$unknown."\n";
        }
    }

    public function safeDown()
    {
        $table = ShopDocument::tableName();
        foreach ((new \yii\db\Query())->from($table)->select(['id', 'document_data'])->andWhere(['like', 'document_data', '"'.BillContracts::SOURCE_KEY.'"'])->each(100, $this->db) as $row) {
            $data = json_decode((string)$row['document_data'], true);
            if (is_array($data) && array_key_exists(BillContracts::SOURCE_KEY, $data)) {
                unset($data[BillContracts::SOURCE_KEY]);
                $this->db->createCommand()->update($table, ['document_data' => json_encode($data, JSON_UNESCAPED_UNICODE)], ['id' => (int)$row['id']])->execute();
            }
        }
    }
}
