<?php

use skeeks\cms\shop\contract\BillContracts;
use skeeks\cms\shop\models\ShopDocument;
use yii\db\Migration;

/**
 * Договоры в CRM, шаг Д1-16: до этого шага источник основания ставился только при
 * создании документа. Если основание сохранённого документа исправили на «Договор № …»,
 * источник оставался «договоров нет», и номер с датой отдавались каждому, кто видит
 * документ. Теперь правка основания пересчитывает источник; здесь перепроверяются
 * документы, сохранённые раньше.
 *
 * Для документа с основанием-договором и состоянием «договоров нет» источник ищется среди
 * договоров его счетов, услуг и клиента: каждая запись основания нашла свой договор —
 * «известны»; иначе остаётся как есть — это ручной текст. Меняется только служебный
 * ключ; повторяема; печать и XML от ключа не зависят.
 */
class m261211_220000__update_shop_document__basis_source_edited extends Migration
{
    public function safeUp()
    {
        $table = ShopDocument::tableName();
        $known = $manual = 0;
        $query = ShopDocument::find()->andWhere(['like', 'document_data', '"state":"'.BillContracts::SOURCE_MANUAL.'"'])->orderBy(['id' => SORT_ASC]);
        foreach ($query->each(100, $this->db) as $document) {
            $data = $document->document_data;
            $data = is_string($data) ? json_decode($data, true) : $data;
            if (!is_array($data) || ($data[BillContracts::SOURCE_KEY]['state'] ?? '') !== BillContracts::SOURCE_MANUAL) {
                continue;
            }
            $stored = BillContracts::storedContractBasis($data);
            if (!$stored['rows'] && !$stored['text']) {
                continue;
            }
            $match = BillContracts::matchSource($stored, array_merge(BillContracts::sourceCandidates($document), BillContracts::contractCandidates($document)));
            if (!$match['complete'] || !$match['ids']) {
                $manual++;
                continue;
            }
            $data[BillContracts::SOURCE_KEY] = BillContracts::sourceValue(BillContracts::SOURCE_KNOWN, $match['ids']);
            $this->db->createCommand()->update($table, ['document_data' => json_encode($data, JSON_UNESCAPED_UNICODE)], ['id' => (int)$document->id])->execute();
            $known++;
        }
        if (!$this->compact) {
            echo "    > shop_document: основание-договор при состоянии «договоров нет» — источник установлен: ".$known.", оставлено ручным текстом: ".$manual."\n";
        }
    }

    public function safeDown()
    {
        return true;
    }
}
