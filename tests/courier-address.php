<?php
// Integration test against a LOCAL site only. Every database change is rolled back.
// Delivery by a courier: an address without a point on the map is kept, and no point 0,0 appears anywhere.
// COURIER_ADDRESS_TEST=local [TEST_APP_ROOT=/app] php tests/courier-address.php ; FAULTS=1 — every rule broken on purpose must be noticed.
if (getenv('COURIER_ADDRESS_TEST') !== 'local') { throw new RuntimeException('Set COURIER_ADDRESS_TEST=local on a disposable local site.'); }
$source = dirname(__DIR__).'/src/delivery/simple/SimpleCheckoutModel.php';
if (getenv('FAULTS')) {
    $faults = [
        'an address without a point is saved with nothing' => ['$hasPoint ? $this->latitude : 0;', '$hasPoint ? $this->latitude : null;'],
        'the other coordinate as well' => ['$hasPoint ? $this->longitude : 0;', '$hasPoint ? $this->longitude : null;'],
        'a point 0,0 in the order' => ['$order->delivery_latitude = $hasPoint ? $this->latitude : null;', '$order->delivery_latitude = (float)$this->latitude;'],
        'the other coordinate of the order' => ['$order->delivery_longitude = $hasPoint ? $this->longitude : null;', '$order->delivery_longitude = (float)$this->longitude;'],
        'two zeros are a point' => ['((float)$latitude || (float)$longitude)', 'true'],
        'a zero meridian is not a point' => ['((float)$latitude || (float)$longitude)', '((float)$latitude && (float)$longitude)'],
        'half of a point' => ['is_numeric($latitude) && is_numeric($longitude)', '(is_numeric($latitude) || is_numeric($longitude))'],
        'the point is lost' => ['$cmsUserAddress->latitude = $hasPoint ? $this->latitude : 0;', '$cmsUserAddress->latitude = 0;'],
    ];
    $missed = 0;
    foreach ($faults as $what => [$from, $to]) {
        $code = str_replace("\r\n", "\n", file_get_contents($source));
        if (substr_count($code, $from) !== 1) { echo "NOT FOUND: $what\n"; ++$missed; continue; }
        $file = tempnam(sys_get_temp_dir(), 'ca'); file_put_contents($file, str_replace($from, $to, $code)); $out = [];
        exec('FAULTS= COURIER_ADDRESS_SRC='.escapeshellarg($file).' '.escapeshellarg(PHP_BINARY).' '.escapeshellarg(__FILE__).' 2>&1', $out, $code); unlink($file);
        if ($code === 0 || !preg_grep('~FAIL|cannot be null~', $out)) { echo "MISSED: $what — ".end($out)."\n"; ++$missed; }
    }
    echo $missed ? "FAILED: $missed\n" : 'OK: '.count($faults)." faults\n";
    exit($missed ? 1 : 0);
}
require (getenv('TEST_APP_ROOT') ?: '/app').'/vendor/skeeks/cms/tests/support/web-app.php';
require getenv('COURIER_ADDRESS_SRC') ?: $source;
use skeeks\cms\models\CmsUser;
use skeeks\cms\models\CmsUserAddress;
use skeeks\cms\shop\delivery\simple\SimpleCheckoutModel;
use skeeks\cms\shop\models\ShopOrder;

$checks = 0;
function check($value, $message) { global $checks; if (!$value) { throw new RuntimeException('FAIL: '.$message); } ++$checks; }
$db = Yii::$app->db;
$tx = $db->beginTransaction();
try {
    $user = new CmsUser(); $user->cms_site_id = Yii::$app->skeeks->site->id; $user->first_name = 'Покупатель'; $user->generateAuthKey();
    check($user->save(false), 'a customer is made');
    $make = static function (array $data) use ($user) {
        $order = new ShopOrder(); $order->cms_user_id = $user->id;
        $model = new SimpleCheckoutModel(); $model->shopOrder = $order; $model->load($data, ''); check($model->validate(), 'the data are right '.json_encode($model->errors));
        $model->modifyOrder($order);
        return $order;
    };
    $address = static function (string $value) use ($user) { return CmsUserAddress::find()->andWhere(['cms_user_id' => $user->id, 'value' => $value])->all(); };
    foreach (['nothing' => [], 'empty strings' => ['latitude' => '', 'longitude' => ''], 'zeros' => ['latitude' => '0', 'longitude' => '0'], 'half of a point' => ['latitude' => '55.75', 'longitude' => ''], 'the other half' => ['latitude' => '', 'longitude' => '37.61']] as $what => $point) {
        $order = $make($point + ['address' => 'Лесная, '.$what, 'floor' => '3']); $rows = $address('Лесная, '.$what);
        check($order->delivery_latitude === null && $order->delivery_longitude === null, $what.': no point in the order'); check($order->delivery_address === 'Лесная, '.$what, $what.': the address of the order');
        check(count($rows) === 1 && $rows[0]->floor === '3', $what.': the address is kept'); check((float)$rows[0]->latitude === 0.0 && (float)$rows[0]->longitude === 0.0 && $rows[0]->coordinates === '', $what.': no point in the address');
        $make($point + ['address' => 'Лесная, '.$what]); check(count($address('Лесная, '.$what)) === 1, $what.': once more, no second address');
    }
    foreach (['a point' => ['55.75', '37.61'], 'the zero meridian' => ['51.48', '0'], 'the equator' => ['0', '32.58'], 'the south and the west' => ['-34.6', '-58.38']] as $what => [$latitude, $longitude]) {
        $order = $make(['address' => $what, 'latitude' => $latitude, 'longitude' => $longitude]); $rows = $address($what);
        check((float)$order->delivery_latitude === (float)$latitude && (float)$order->delivery_longitude === (float)$longitude && $order->delivery_latitude !== null, $what.': in the order');
        check(count($rows) === 1 && (float)$rows[0]->latitude === (float)$latitude && (float)$rows[0]->longitude === (float)$longitude, $what.': in the address');
    }
    $count = CmsUserAddress::find()->andWhere(['cms_user_id' => $user->id])->count(); $id = $address('a point')[0]->id;
    $order = $make(['cms_user_address_id' => $id, 'address' => 'a point']); check((int)$order->cms_user_address_id === $id && CmsUserAddress::find()->andWhere(['cms_user_id' => $user->id])->count() === $count, 'a saved address is only named');
} finally { $tx->rollBack(); }
echo "OK: $checks checks\n";
