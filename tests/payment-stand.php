<?php
/**
 * Payments of YooKassa on the stand application and database: repeated opening, notifications, a payment of an earlier
 * attempt, payments made outside the site, double payments. YooKassa is replaced, nothing is sent, all rows are rolled back.
 *
 * Usage: YOOKASSA_TEST=local php tests/payment-stand.php
 */

if (getenv('YOOKASSA_TEST') !== 'local') {
    throw new RuntimeException('Set YOOKASSA_TEST=local.');
}
define('ROOT_DIR', getenv('TEST_APP_ROOT') ?: '/app');
define('YII_ENV', 'dev');
define('YII_DEBUG', true);
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
ob_start();
require ROOT_DIR.'/vendor/skeeks/cms/bootstrap.php';
$config = new Yiisoft\Config\Config(new Yiisoft\Config\ConfigPaths(ROOT_DIR, 'config'), null, [Yiisoft\Config\Modifier\RecursiveMerge::groups('web', 'web-'.ENV, 'params', 'params-web-'.ENV)], 'params-web-'.ENV);
$c = $config->get($config->has('web-'.ENV) ? 'web-'.ENV : 'web');
$c['components']['request']['scriptFile'] = ROOT_DIR.'/frontend/web/index.php';
$c['components']['request']['scriptUrl'] = '/index.php';
$c['components']['request']['hostInfo'] = 'http://localhost';
$c['components']['user']['enableSession'] = false;
new yii\web\Application($c);
Yii::$app->errorHandler->unregister();
Yii::$app->mailer->useFileTransport = true;
Yii::$app->mailer->fileTransportPath = sys_get_temp_dir();

use skeeks\cms\shop\models\ShopBill;
use skeeks\cms\shop\models\ShopOrder;
use skeeks\cms\shop\models\ShopPayment;
use skeeks\cms\shop\models\ShopPaySystem;
use skeeks\cms\shop\yookassa\controllers\YookassaController;
use skeeks\cms\shop\yookassa\YookassaPaysystemHandler;

class FakeYookassa extends YooKassa\Client
{
    public static $payments = [];
    public static $requests = [];
    public static $keys = [];
    public static $captured = [];
    public static $down = false;
    public static $loseAnswer = false;

    public static function object(string $id)
    {
        return new YooKassa\Request\Payments\PaymentResponse(self::$payments[$id]);
    }
    public function getPaymentInfo($paymentId)
    {
        self::$requests[] = $paymentId;
        if (self::$down) {
            throw new RuntimeException('no connection');
        }
        if (!isset(self::$payments[$paymentId])) {
            throw new YooKassa\Common\Exceptions\NotFoundException();
        }
        return self::object($paymentId);
    }
    public function createPayment($payment, $idempotenceKey = null)
    {
        // The real builder checks the request.
        $built = YooKassa\Request\Payments\CreatePaymentRequest::builder()->build(array_diff_key($payment, ['receipt' => 1]));
        if (!isset(self::$keys[$idempotenceKey])) {
            $id = sprintf('32c00000-000f-5000-b000-%012d', count(self::$payments) + 1);
            self::$keys[$idempotenceKey] = $id;
            self::$payments[$id] = ['id' => $id, 'status' => 'pending', 'paid' => false, 'refundable' => false, 'test' => false,
                'amount' => ['value' => number_format((float)$payment['amount']['value'], 2, '.', ''), 'currency' => 'RUB'],
                'created_at' => '2026-12-25T10:00:00.000Z', 'metadata' => $built->getMetadata()->toArray(), 'recipient' => ['account_id' => '1', 'gateway_id' => '1'],
                'confirmation' => ['type' => 'redirect', 'confirmation_url' => 'https://pay.example/'.$id]];
        }
        if (self::$loseAnswer) {
            self::$loseAnswer = false;
            throw new RuntimeException('answer lost');
        }
        return self::object(self::$keys[$idempotenceKey]);
    }
    public function capturePayment($captureRequest, $paymentId, $idempotencyKey = null)
    {
        self::$captured[] = [$paymentId, $captureRequest['amount']['value']];
    }
}

class TestYookassaHandler extends YookassaPaysystemHandler
{
    public $shop_id = 1;
    public $secret_key = 'test_secret';
    public static $problems = [];
    public function getClient() { return new FakeYookassa(); }
    protected function reportProblem(ShopBill $shopBill, $text, $paymentId)
    {
        self::$problems[] = $text;
        parent::reportProblem($shopBill, $text, $paymentId);
    }
}
Yii::$container->set(YookassaPaysystemHandler::class, TestYookassaHandler::class);

$checks = 0;
$check = static function ($condition, string $message) use (&$checks) {
    $checks++;
    if (!$condition) {
        throw new RuntimeException('FAIL: '.$message);
    }
};
$outer = Yii::$app->db->beginTransaction();
try {
    $system = new ShopPaySystem(['name' => 'Test YooKassa', 'component' => 'yookassa', 'component_config' => ['shop_id' => 1, 'secret_key' => 'test_secret']]);
    $check($system->save(), 'pay system '.print_r($system->errors, true));
    $sample = ShopOrder::find()->orderBy(['id' => SORT_DESC])->limit(1)->one();
    if (!$sample) {
        throw new RuntimeException('The stand needs an order.');
    }
    $newOrder = static function () use ($sample, $system): ShopOrder {
        // A copy of a row: saving a new order model would run the cart logic.
        $row = (new yii\db\Query())->from(ShopOrder::tableName())->where(['id' => $sample->id])->one();
        unset($row['id']);
        $row['code'] = Yii::$app->security->generateRandomString();
        $row['paid_at'] = null;
        $row['shop_pay_system_id'] = $system->id;
        $row['amount'] = 1500;
        $row['currency_code'] = 'RUB';
        $row['is_created'] = 1;
        $row['cms_user_id'] = (int)skeeks\cms\models\CmsUser::find()->min('id');
        $row['contact_email'] = 'buyer@example.test';
        $row['delivery_amount'] = 0;
        foreach (['external_id', 'shop_cart_id'] as $name) {
            if (array_key_exists($name, $row)) {
                $row[$name] = null;
            }
        }
        Yii::$app->db->createCommand()->insert(ShopOrder::tableName(), $row)->execute();
        return ShopOrder::findOne(Yii::$app->db->getLastInsertID());
    };
    $open = static function (ShopOrder $order): string {
        $handler = $order->shopPaySystem->handler;
        return (string)$handler->actionPayOrder(ShopOrder::findOne($order->id))->headers->get('location');
    };
    $notify = static function (array $payment, string $event = 'payment.succeeded') {
        Yii::$app->request->setRawBody(json_encode(['type' => 'notification', 'event' => $event, 'object' => $payment]));
        return (new YookassaController('yookassa', Yii::$app->getModule('yookassa')))->actionPaymentListener();
    };
    $bill = static function (ShopOrder $order): ShopBill {
        return ShopBill::find()->andWhere(['shop_order_id' => $order->id])->orderBy(['id' => SORT_DESC])->one();
    };
    $paid = static function (string $id) {
        FakeYookassa::$payments[$id]['status'] = 'succeeded';
        FakeYookassa::$payments[$id]['paid'] = true;
        return FakeYookassa::$payments[$id];
    };
    $payments = static function (ShopOrder $order): int {
        return (int)ShopPayment::find()->andWhere(['shop_order_id' => $order->id])->count();
    };

    // An ordinary payment; a second click returns to the same page.
    $order = $newOrder();
    $url = $open($order);
    $first = $bill($order)->external_id;
    $check($url === 'https://pay.example/'.$first, 'the first click opens a payment: '.$url);
    $check(FakeYookassa::$payments[$first]['metadata']['shop_bill_id'] === (string)$bill($order)->id && $bill($order)->code, 'the payment carries the bill');
    $check($open($order) === $url && count(FakeYookassa::$payments) === 1, 'the second click returns to the same payment');
    $check($notify($paid($first)) === 'Ok' && $bill($order)->paid_at && ShopOrder::findOne($order->id)->paid_at && $payments($order) === 1, 'the notification pays the bill and the order');
    $check($notify(FakeYookassa::$payments[$first]) === 'Ok' && $payments($order) === 1, 'a repeated notification changes nothing');
    try {
        $open($order);
        $check(false, 'a paid order does not open a payment');
    } catch (yii\base\UserException $e) {
        $check(count(FakeYookassa::$payments) === 1, 'no payment for a paid order');
    }

    // An outage is not a reason to create a second payment.
    $order = $newOrder();
    $open($order);
    $a = $bill($order)->external_id;
    FakeYookassa::$down = true;
    $n = count(FakeYookassa::$payments);
    try {
        $open($order);
        $check(false, 'an outage must stop');
    } catch (yii\base\UserException $e) {
        $check(count(FakeYookassa::$payments) === $n, 'no second payment during an outage');
    }
    FakeYookassa::$down = false;

    // The payment was canceled: a new one, and the earlier one still finds the bill (an old payment page).
    FakeYookassa::$payments[$a]['status'] = 'canceled';
    $open($order);
    $b = $bill($order)->external_id;
    $check($a !== $b && $bill($order)->external_data['payments'] === [$a, $b], 'a new attempt after cancellation keeps the history');
    $check($notify(FakeYookassa::$payments[$a], 'payment.canceled') === 'Ok' && !$bill($order)->paid_at && $bill($order)->external_id === $b, 'a cancellation of the old attempt changes nothing');
    $check($notify($paid($a)) === 'Ok' && $bill($order)->paid_at && $bill($order)->external_id === $a && $payments($order) === 1, 'the money of an earlier attempt pays the bill');
    $problems = count(TestYookassaHandler::$problems);
    $check($notify($paid($b)) === 'Ok' && $payments($order) === 1 && count(TestYookassaHandler::$problems) === $problems + 1, 'the second money is reported, not booked');
    $check($notify(FakeYookassa::$payments[$a]) === 'Ok' && count(TestYookassaHandler::$problems) === $problems + 1, 'the booked payment is not reported');

    // The notification is late: the click itself books the money.
    $order = $newOrder();
    $open($order);
    $paid($bill($order)->external_id);
    $check(strpos($open($order), 'pay.example') === false && $bill($order)->paid_at && $payments($order) === 1, 'a click after payment books it and returns to the order');

    // The answer to the creation was lost: the repeat gets the same payment.
    $order = $newOrder();
    $n = count(FakeYookassa::$payments);
    FakeYookassa::$loseAnswer = true;
    try {
        $open($order);
    } catch (RuntimeException $e) {
    }
    $open($order);
    $check(count(FakeYookassa::$payments) === $n + 1, 'a lost answer does not make a second payment');

    // Two-step payment.
    FakeYookassa::$payments[$bill($order)->external_id]['status'] = 'waiting_for_capture';
    $notify(FakeYookassa::$payments[$bill($order)->external_id], 'payment.waiting_for_capture');
    $check(FakeYookassa::$captured === [[$bill($order)->external_id, '1500.00']] && !$bill($order)->paid_at, 'a held payment is captured');

    // Payments that are not of this site.
    $requests = count(FakeYookassa::$requests);
    $foreign = ['id' => '32bf24b8-000f-5001-9000-1bae58501019', 'status' => 'succeeded', 'metadata' => ['cms_name' => 'link_invoice', 'orderNumber' => '209514-1632']];
    $check($notify($foreign) === 'Ok' && count(FakeYookassa::$requests) === $requests, 'an invoice of the YooKassa cabinet is accepted silently');
    $check($notify(['id' => 'x', 'metadata' => ['shop_bill_id' => (string)$bill($order)->id, 'shop_bill_code' => 'wrong']]) === 'Ok' && count(FakeYookassa::$requests) === $requests, 'a wrong bill code');
    $check($notify(['id' => $bill($order)->external_id], 'refund.succeeded') === 'Ok' && count(FakeYookassa::$requests) === $requests, 'a refund is not a payment');
    Yii::$app->request->setRawBody('not json');
    $check((new YookassaController('yookassa', Yii::$app->getModule('yookassa')))->actionPaymentListener() === 'Ok', 'broken body');

    // A forged notification: the state is taken from YooKassa.
    $forged = FakeYookassa::$payments[$bill($order)->external_id];
    FakeYookassa::$payments[$forged['id']]['status'] = 'pending';
    $forged['status'] = 'succeeded';
    $check($notify($forged) === 'Ok' && !$bill($order)->paid_at, 'a forged state does not pay the bill');
    // Another payment with the metadata of this bill in the notification only.
    FakeYookassa::$payments['other'] = ['id' => '32c00000-000f-5000-b000-999999999999', 'metadata' => []] + $paid($first);
    $check($notify(['id' => 'other', 'metadata' => $forged['metadata']]) === 'Ok' && !$bill($order)->paid_at, 'the mark is checked in the payment itself');
    // Another amount.
    FakeYookassa::$payments[$forged['id']]['amount']['value'] = '10.00';
    $problems = count(TestYookassaHandler::$problems);
    $check($notify($paid($forged['id'])) === 'Ok' && !$bill($order)->paid_at && count(TestYookassaHandler::$problems) === $problems + 1, 'another amount is reported');

    $log = '';
    foreach (Yii::getLogger()->messages as $message) {
        $log .= is_string($message[0]) ? $message[0] : '';
    }
    $check(strpos($log, 'test_secret') === false, 'the secret key is not logged');
} finally {
    $outer->rollBack();
}
ob_end_clean();
echo "OK, checks: $checks\n";
