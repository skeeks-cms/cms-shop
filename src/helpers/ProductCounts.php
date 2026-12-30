<?php

namespace skeeks\cms\shop\helpers;

use yii\caching\CacheInterface;
use yii\caching\DummyCache;
use yii\db\ActiveQuery;
use yii\db\Connection;
use yii\db\Exception;
use yii\db\Query;

/**
 * Сколько товаров магазин сейчас показывает: у каждого бренда, каждой коллекции, каждого раздела вместе с подразделами и всего.
 *
 * Какие товары показаны, решает не этот класс: он получает готовый запрос (blocks\ShownProducts::query()) и считает его строки. Товар с вариантами — один,
 * товар в двух подразделах — тоже один.
 *
 * Перебор каталога дорог для показа, поэтому числа считаются разом и хранятся до LIFE секунд, одни на всех посетителей. С возраста FRESH их обновляет
 * один запрос, остальные в это время получают прежние; старше LIFE прежних никто не получит — ждут нового. Возраст идёт от начала пересчёта: изменение,
 * которое случилось посреди него, попадёт в следующий.
 */
final class ProductCounts
{
    const FRESH = 480;
    const LIFE = 600;
    /** Сколько ждать чужой пересчёт. Дольше — считаем сами: показ важнее. */
    const WAIT = 10;
    /** Меняется вместе с тем, что лежит в кеше. */
    const FORMAT = 1;

    /** @var array|null */
    private $entry;
    /** @var array|null */
    private $inside;

    /**
     * @param \Closure $shown показанные товары: function (): ActiveQuery, одна строка на товар, псевдоним товара — shopProduct
     * @param array|null $key от чего зависит ответ, кроме самих товаров; null — хранить нельзя
     */
    public function __construct(private \Closure $shown, private int $siteId, private ?array $key, private ?CacheInterface $cache, private Connection $db)
    {
        $this->cache = $cache instanceof DummyCache ? null : $cache;
    }

    public function total(): int
    {
        return $this->entry()['products'];
    }

    /** @return array<int, int> номер бренда => сколько показано товаров; без товаров бренда нет. Включён ли сам бренд, здесь не проверяется */
    public function brands(): array
    {
        return $this->entry()['brands'];
    }

    /** @return array<int, int> то же для коллекций */
    public function collections(): array
    {
        return $this->entry()['collections'];
    }

    /** @return array<int, int> действующие разделы; товар подраздела считается, если путь к нему идёт через действующие */
    public function sections(): array
    {
        return $this->entry()['sections'];
    }

    /** @return int[] бренды, у которых есть показанный товар в этом разделе или его подразделах */
    public function brandsIn(int $sectionId): array
    {
        return $this->inside()['brands'][$sectionId] ?? [];
    }

    /** @return int[] */
    public function collectionsIn(int $sectionId): array
    {
        return $this->inside()['collections'][$sectionId] ?? [];
    }

    /** До какого времени эти числа можно показывать. */
    public function until(): int
    {
        return $this->entry()['at'] + self::LIFE;
    }

    private function entry(): array
    {
        if ($this->entry !== null && self::age($this->entry) < self::LIFE) {
            return $this->entry;
        }
        $this->inside = null;

        return $this->entry = $this->find();
    }

    private function find(): array
    {
        if ($this->key === null || $this->cache === null) {
            return $this->count();
        }
        $known = $this->read('counts');
        if ($known && self::age($known) < self::FRESH) {
            return $known;
        }
        // В чужой транзакции видно то, чего другие ещё не видят, или уже прошедшее: такой ответ не для всех.
        if ($this->db->getTransaction() !== null || ($this->db->pdo && $this->db->pdo->inTransaction())) {
            return $known ?: $this->count();
        }
        $isLocked = $this->lock($known ? 0 : self::WAIT);
        try {
            // Пока ждали, их мог сосчитать другой.
            $again = $this->read('counts');
            if ($again && (!$isLocked || self::age($again) < self::FRESH)) {
                return $again;
            }

            return $this->count();
        } finally {
            $isLocked && $this->unlock();
        }
    }

    /** Кто в каком разделе. Нужно только отбору по разделу, поэтому лежит отдельно. */
    private function inside(): array
    {
        $entry = $this->entry();
        // Числа и состав разделов лежат рядом, но читаются по очереди: между чтениями их мог обновить другой. Тогда — ещё раз.
        for ($try = 0; $this->inside === null; $try++) {
            $inside = $this->read('inside');
            if ($inside && $inside['mark'] === $entry['mark']) {
                $this->inside = $inside;
            } elseif ($try) {
                $this->entry = $this->count();
            } else {
                $this->entry = null;
                $entry = $this->entry();
            }
        }

        return $this->inside;
    }

    private static function age(array $entry): int
    {
        $age = time() - $entry['at'];

        // Часы перевели назад: такому возрасту верить нельзя.
        return $age < 0 ? PHP_INT_MAX : $age;
    }

    private function read(string $part): ?array
    {
        $value = $this->cache->get($this->name($part));

        return is_array($value) && ($part !== 'counts' || self::age($value) < self::LIFE) ? $value : null;
    }

    private function name(string $part): array
    {
        return [self::class, self::FORMAT, $part, $this->key];
    }

    private function lock(int $wait): bool
    {
        try {
            return $this->db->driverName === 'mysql' && (int)$this->db->useMaster(fn ($db) => $db->createCommand('SELECT GET_LOCK(:name, :wait)', [':name' => $this->lockName(), ':wait' => $wait])->queryScalar()) === 1;
        } catch (Exception $e) { // замки двух запросов закольцевались: считаем без замка
            return false;
        }
    }

    private function unlock(): void
    {
        $this->db->useMaster(fn ($db) => $db->createCommand('SELECT RELEASE_LOCK(:name)', [':name' => $this->lockName()])->queryScalar());
    }

    /** Замок общий на весь сервер базы, а сайтов на нём много. */
    private function lockName(): string
    {
        return 'sx-counts-'.md5(serialize([$this->db->dsn, $this->name(''), $this->cache->buildKey('')]));
    }

    private function count(): array
    {
        $at = time();
        [$counts, $this->inside] = $this->calculate();
        $entry = ['at' => $at, 'mark' => bin2hex(random_bytes(8))] + $counts;
        $this->inside['mark'] = $entry['mark'];
        if ($this->key !== null && $this->cache !== null && $this->db->getTransaction() === null) {
            $this->cache->set($this->name('inside'), $this->inside, self::LIFE);
            $this->cache->set($this->name('counts'), $entry, self::LIFE);
        }

        return $entry;
    }

    /** Один проход по показанным товарам: четыре запроса, сколько бы ни было брендов и разделов. */
    private function calculate(): array
    {
        /** @var ActiveQuery $query */
        $query = ($this->shown)();
        $table = $query->modelClass::tableName();
        // MIN — у товара по одному бренду и разделу, а размноженные ценами и складами строки собраны в группу: ONLY_FULL_GROUP_BY.
        $rows = $query->orderBy([])->select(["$table.id", 'MIN(shopProduct.brand_id)', "MIN($table.tree_id)"])->createCommand($this->db)->queryAll(\PDO::FETCH_NUM);
        $brandOf = $placesOf = [];
        foreach ($rows as [$id, $brand, $section]) {
            $brandOf[$id] = (int)$brand;
            $placesOf[$id] = (int)$section;
        }
        unset($rows);
        $extra = $this->links('{{%cms_content_element_tree}}', 'element_id', 'tree_id', $brandOf);
        $links = $this->links('{{%shop_product2collection}}', 'shop_product_id', 'shop_collection_id', $brandOf);
        $paths = $this->paths();

        $brands = $sections = $collections = $brandsIn = $collectionsIn = [];
        // Товаров с одним разделом большинство, они складываются по парам «раздел, бренд». Остальные — поштучно: в общем для подразделов разделе такой товар один.
        $pairs = [];
        $up = function (array $places) use ($paths): array {
            $all = [];
            foreach ($places as $place) {
                $all += $paths[$place] ?? [];
            }

            return $all;
        };
        foreach ($brandOf as $id => $brand) {
            $brand && $brands[$brand] = ($brands[$brand] ?? 0) + 1;
            if (!isset($extra[$id])) {
                $pairs[$placesOf[$id]][$brand] = ($pairs[$placesOf[$id]][$brand] ?? 0) + 1;
                continue;
            }
            foreach ($up([$placesOf[$id], ...$extra[$id]]) as $section => $true) {
                $sections[$section] = ($sections[$section] ?? 0) + 1;
                $brand && $brandsIn[$section][$brand] = true;
            }
        }
        foreach ($pairs as $place => $list) {
            foreach ($paths[$place] ?? [] as $section => $true) {
                $sections[$section] = ($sections[$section] ?? 0) + array_sum($list);
                $brandsIn[$section] = ($brandsIn[$section] ?? []) + array_diff_key($list, [0 => 0]);
            }
        }
        $pairs = [];
        foreach ($links as $id => $list) {
            foreach ($list as $collection) {
                $collections[$collection] = ($collections[$collection] ?? 0) + 1;
                foreach ([$placesOf[$id], ...($extra[$id] ?? [])] as $place) {
                    $pairs[$place][$collection] = true;
                }
            }
        }
        foreach ($pairs as $place => $list) {
            foreach ($paths[$place] ?? [] as $section => $true) {
                $collectionsIn[$section] = ($collectionsIn[$section] ?? []) + $list;
            }
        }

        return [['products' => count($brandOf), 'brands' => $brands, 'collections' => $collections, 'sections' => $sections],
            ['brands' => array_map('array_keys', $brandsIn), 'collections' => array_map('array_keys', $collectionsIn)]];
    }

    /**
     * Связи показанных товаров. Читаются отрезком номеров по индексу, без соединения с товарами: оно втрое дороже, а лишнее отсеивается здесь же.
     *
     * @param array<int, int> $shown номер товара => что угодно
     * @return array<int, int[]>
     */
    private function links(string $links, string $product, string $target, array $shown): array
    {
        $result = [];
        $ids = array_keys($shown);
        foreach ($ids ? (new Query)->select([$product, $target])->from($links)->where(['between', $product, min($ids), max($ids)])->createCommand($this->db)->queryAll(\PDO::FETCH_NUM) : [] as [$id, $to]) {
            isset($shown[$id]) && $result[$id][] = (int)$to;
        }

        return $result;
    }

    /** Действующий раздел => он сам и разделы над ним, до первого выключенного. @return array<int, array<int, true>> */
    private function paths(): array
    {
        // Родителя у главной страницы нет: ноль вместо пустого, иначе isset() принял бы её за выключенную.
        $parents = array_map('intval', (new Query)->select(['id', 'pid'])->from('{{%cms_tree}}')->where(['cms_site_id' => $this->siteId, 'active' => 'Y'])->createCommand($this->db)->queryAll(\PDO::FETCH_KEY_PAIR));
        $paths = [];
        foreach ($parents as $id => $pid) {
            $path = [];
            for ($at = (int)$id; isset($parents[$at]) && !isset($path[$at]); $at = $parents[$at]) {
                $path[$at] = true;
            }
            $paths[(int)$id] = $path;
        }

        return $paths;
    }
}
