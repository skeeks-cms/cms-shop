<?php

use skeeks\cms\shop\contract\BillContracts;
use skeeks\cms\shop\models\ShopDocument;
use yii\db\Migration;

/**
 * Договоры в CRM, шаг Д1-14: перепроверка источников основания, уже помеченных
 * «известны». Первая редакция m261211_180000 принимала прежний перечень шага Д1-13 без
 * сверки, а тот мог быть неполным (основание из двух договоров, один без номера — один
 * id): сотруднику, который видит только записанный договор, отдавались обе строки.
 *
 * Для каждого документа с основанием-договором и состоянием «известны» источники
 * подтверждаются заново по каждой записи основания (BillContracts::confirmedSource()):
 * подтвердились — записывается полный перечень; нет — «источник неизвестен», и основание
 * называется только администратору. Там, где m261211_180000 применена уже в исправленной
 * редакции, миграция ничего не меняет. Повторяема; печать и XML от ключа не зависят.
 *
 * Запускается один раз при обновлении: позже проверка «по номеру и дате» была бы строже
 * нужного для документа, чей договор перенумеровали после выпуска, — его источники
 * перенесены из счёта по id и в перепроверке не нуждаются.
 */
class m261211_210000__update_shop_document__basis_source_verify extends Migration
{
    public function safeUp()
    {
        $table = ShopDocument::tableName();
        $kept = $completed = $unknown = 0;
        $query = ShopDocument::find()->andWhere(['like', 'document_data', '"state":"'.BillContracts::SOURCE_KNOWN.'"'])->orderBy(['id' => SORT_ASC]);
        foreach ($query->each(100, $this->db) as $document) {
            $data = $document->document_data;
            $data = is_string($data) ? json_decode($data, true) : $data;
            $current = is_array($data) && isset($data[BillContracts::SOURCE_KEY]) && is_array($data[BillContracts::SOURCE_KEY]) ? $data[BillContracts::SOURCE_KEY] : null;
            if (!$current || ($current['state'] ?? '') !== BillContracts::SOURCE_KNOWN) {
                continue;
            }
            $stored = BillContracts::storedContractBasis($data);
            if (!$stored['rows'] && !$stored['text']) {
                continue;
            }
            $ids = array_values(array_unique(array_filter(array_map('intval', (array)($current['ids'] ?? [])))));
            $confirmed = BillContracts::confirmedSource($document, $stored, $ids);
            $source = $confirmed !== null ? BillContracts::sourceValue(BillContracts::SOURCE_KNOWN, $confirmed) : BillContracts::sourceValue(BillContracts::SOURCE_UNKNOWN);
            $before = $ids;
            $after = $source['ids'];
            sort($before);
            sort($after);
            if ($source['state'] === BillContracts::SOURCE_KNOWN && $before === $after) {
                $kept++;
                continue;
            }
            $source['state'] === BillContracts::SOURCE_KNOWN ? $completed++ : $unknown++;
            $data[BillContracts::SOURCE_KEY] = $source;
            $this->db->createCommand()->update($table, ['document_data' => json_encode($data, JSON_UNESCAPED_UNICODE)], ['id' => (int)$document->id])->execute();
        }
        if (!$this->compact) {
            echo "    > shop_document: источники подтверждены — ".$kept.", перечень дополнен или исправлен — ".$completed.", источник неизвестен — ".$unknown."\n";
        }
    }

    public function safeDown()
    {
        return true;
    }
}
