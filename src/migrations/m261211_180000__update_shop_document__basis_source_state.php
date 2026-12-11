<?php

use skeeks\cms\shop\contract\BillContracts;
use skeeks\cms\shop\models\ShopDocument;
use yii\db\Migration;

/**
 * Договоры в CRM, шаг Д1-14: источники основания документа хранятся с явным состоянием
 * (`document_data.basis_source.state`): «известны» (перечень id), «договоров нет,
 * основание введено вручную», «источник неизвестен». Пустой перечень сам по себе больше
 * ничего не значит: у договора без номера сопоставление шага Д1-13 давало пустой
 * перечень, и он читался как ручной ввод.
 *
 * Здесь перепроверяются документы, у которых состояния нет:
 * - основания-договора в документе нет — «договоров нет»;
 * - перечень источников уже записан (шаг Д1-13) — принимается, только если его договоры
 *   покрывают каждую запись основания: тот шаг сохранял и неполное совпадение, и у
 *   основания из двух договоров (один без номера) оставался один id;
 * - иначе источник ищется по нынешним связям документа: договоры основания его счетов и
 *   договоры услуг, с которыми записанное основание совпало целиком (договор без номера
 *   узнаётся по дате); не установился — «источник неизвестен», и основание такого
 *   документа в интерфейсе и API называется только администратору
 *   (BillContracts::confirmedSource()).
 *
 * Меняется только служебный ключ; повтор ничего не делает; печать и XML от него не
 * зависят. Откат убирает состояние (остаётся перечень шага Д1-13).
 */
class m261211_180000__update_shop_document__basis_source_state extends Migration
{
    public function safeUp()
    {
        $table = ShopDocument::tableName();
        $known = $manual = $unknown = 0;
        $query = ShopDocument::find()->andWhere(['or', ['document_data' => null], ['not like', 'document_data', '"state":"']])->orderBy(['id' => SORT_ASC]);
        foreach ($query->each(100, $this->db) as $document) {
            $data = $document->document_data;
            $data = is_string($data) ? json_decode($data, true) : $data;
            $data = is_array($data) ? $data : [];
            $current = isset($data[BillContracts::SOURCE_KEY]) && is_array($data[BillContracts::SOURCE_KEY]) ? $data[BillContracts::SOURCE_KEY] : [];
            if (!empty($current['state'])) {
                continue;
            }
            $stored = BillContracts::storedContractBasis($data);
            $ids = array_filter(array_map('intval', (array)($current['ids'] ?? [])));
            if (!$stored['rows'] && !$stored['text']) {
                $source = BillContracts::sourceValue(BillContracts::SOURCE_MANUAL);
                $manual++;
            } elseif (($confirmed = BillContracts::confirmedSource($document, $stored, $ids)) !== null) {
                // И прежний перечень шага Д1-13 принимается только подтверждённым по каждой записи основания.
                $source = BillContracts::sourceValue(BillContracts::SOURCE_KNOWN, $confirmed);
                $known++;
            } else {
                $source = BillContracts::sourceValue(BillContracts::SOURCE_UNKNOWN);
                $unknown++;
            }
            $data[BillContracts::SOURCE_KEY] = $source;
            // Мимо save(): служебная запись — не правка документа сотрудником.
            $this->db->createCommand()->update($table, ['document_data' => json_encode($data, JSON_UNESCAPED_UNICODE)], ['id' => (int)$document->id])->execute();
        }
        if (!$this->compact) {
            echo "    > shop_document: источники основания — известны: ".$known.", договоров нет: ".$manual.", источник неизвестен: ".$unknown."\n";
        }
    }

    public function safeDown()
    {
        $table = ShopDocument::tableName();
        foreach ((new \yii\db\Query())->from($table)->select(['id', 'document_data'])->andWhere(['like', 'document_data', '"state":"'])->each(100, $this->db) as $row) {
            $data = json_decode((string)$row['document_data'], true);
            if (is_array($data) && isset($data[BillContracts::SOURCE_KEY]['state'])) {
                unset($data[BillContracts::SOURCE_KEY]['state']);
                $this->db->createCommand()->update($table, ['document_data' => json_encode($data, JSON_UNESCAPED_UNICODE)], ['id' => (int)$row['id']])->execute();
            }
        }
    }
}
