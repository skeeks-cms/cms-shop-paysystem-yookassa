<?php
/**
 * @link https://cms.skeeks.com/
 * @copyright Copyright (c) 2010 SkeekS
 * @license https://cms.skeeks.com/license/
 * @author Semenov Alexander <semenov@skeeks.com>
 */

namespace skeeks\cms\shop\yookassa;

use skeeks\cms\helpers\StringHelper;
use skeeks\cms\shop\models\ShopBill;
use skeeks\cms\shop\models\ShopOrder;
use skeeks\cms\shop\models\ShopPayment;
use skeeks\cms\shop\paysystem\PaysystemHandler;
use skeeks\yii2\form\fields\BoolField;
use skeeks\yii2\form\fields\FieldSet;
use skeeks\yii2\form\fields\NumberField;
use skeeks\yii2\form\fields\SelectField;
use yii\base\Exception;
use yii\base\UserException;
use yii\mutex\MysqlMutex;
use yii\helpers\ArrayHelper;
use YooKassa\Client;
use YooKassa\Common\Exceptions\NotFoundException;

/**
 * @author Semenov Alexander <semenov@skeeks.com>
 */
class YookassaPaysystemHandler extends PaysystemHandler
{
    /**
     * @var integer
     */
    public $shop_id = '';

    /**
     * @var string
     */
    public $secret_key = '';

    /**
     * @var string
     */
    public $tax_system_code = '';

    /**
     * @var bool Отправлять данные по чекам?
     */
    public $is_receipt = false;

    /**
     * @var string Признак способа расчета
     */
    public $payment_mode = "full_payment";

    /**
     * @return array
     */
    static public function descriptorConfig()
    {
        return array_merge(parent::descriptorConfig(), [
            'name' => "Yookassa",
        ]);
    }


    public function rules()
    {
        return ArrayHelper::merge(parent::rules(), [
            [['shop_id'], 'required'],
            [['shop_id'], 'integer'],
            [['secret_key'], 'required'],
            [['secret_key'], 'string'],
            [['tax_system_code'], 'string'],
            [['is_receipt'], 'boolean'],
            [['payment_mode'], 'string'],
        ]);
    }

    public function attributeLabels()
    {
        return ArrayHelper::merge(parent::attributeLabels(), [
            'shop_id'    => "ID магазина",
            'secret_key' => "Секретный ключ",
            'tax_system_code' => "Система налогообложения магазина",
            'payment_mode' => "Признак способа расчета",
            'is_receipt' => "Отправлять данные для формирования чеков?",
        ]);
    }

    public function attributeHints()
    {
        return ArrayHelper::merge(parent::attributeHints(), [
            'shop_id'    => "shop_id",
            'secret_key' => "secret_key",
            'tax_system_code' => "Используется при формировании чека",
            'is_receipt' => "Необходимо передавать, если вы отправляете данные для формирования чеков по одному из сценариев: Платеж и чек одновременно или Сначала чек, потом платеж.",
        ]);
    }


    /**
     * @return array
     */
    public function getConfigFormFields()
    {
        return [
            'main' => [
                'class'  => FieldSet::class,
                'name'   => 'Основные',
                'fields' => [
                    'shop_id'    => [
                        'class' => NumberField::class,
                    ],
                    'secret_key',
                    'is_receipt' => [
                        'class'     => BoolField::class,
                        'allowNull' => false,
                    ],
                    'payment_mode' => [
                        'class'     => SelectField::class,
                        'items' => [
                            'full_payment' => "	Полный расчет",
                            'full_prepayment' => "Полная предоплата",
                        ],
                    ],
                    'tax_system_code' => [
                        'class'     => SelectField::class,
                        'items' => [
                            '' => "Не выбрана... берется из настроек магазина",
                            '1' => "Общая система налогообложения",
                            '2' => "Упрощенная (УСН, доходы)",
                            '3' => "Упрощенная (УСН, доходы минус расходы)",
                            '4' => "Единый налог на вмененный доход (ЕНВД)",
                            '5' => "Единый сельскохозяйственный налог (ЕСН)",
                            '6' => "Патентная система налогообложения",
                        ],
                    ],
                ],
            ],

        ];
    }

    /**
     * Переход к оплате. Пока прошлый платёж по счёту ждёт оплаты, покупатель возвращается к нему: второй платёж
     * создаётся, только если ЮKassa подтвердила, что прошлый отменён или не существует.
     *
     * @param ShopOrder $shopOrder
     * @return \yii\console\Response|\yii\web\Response
     */
    public function actionPayOrder(ShopOrder $shopOrder)
    {
        $mutex = new MysqlMutex(['db' => ShopOrder::getDb()]);
        $lockName = 'yookassa-pay-order-'.$shopOrder->id;
        if (!$mutex->acquire($lockName, 10)) {
            throw new UserException('Оплата уже открывается. Повторите попытку через несколько секунд.');
        }
        try {
            return $this->payOrderUnderLock($shopOrder);
        } finally {
            $mutex->release($lockName);
        }
    }

    protected function payOrderUnderLock(ShopOrder $shopOrder)
    {
        $this->assertOrderUnpaid($shopOrder);
        $model = $this->getShopBill($shopOrder);

        if ($model->external_id) {
            $payment = $this->findPayment($model->external_id);
            $status = $payment ? (string)$payment->getStatus() : 'canceled';

            if (in_array($status, ['succeeded', 'waiting_for_capture'], true)) {
                // Деньги уже есть, а уведомление ещё не пришло.
                $this->settle($model, $payment);
                return \Yii::$app->response->redirect($shopOrder->getUrl([], true));
            }
            if ($status === 'pending') {
                $url = $payment->getConfirmation() ? (string)$payment->getConfirmation()->getConfirmationUrl() : '';
                if ($url === '') {
                    throw new UserException('Оплата уже обрабатывается. Подождите несколько минут и обновите страницу заказа.');
                }
                return \Yii::$app->response->redirect($url);
            }
            if ($status !== 'canceled') {
                throw new UserException('Не удалось проверить состояние оплаты. Повторите попытку позже.');
            }
            // Пока шла проверка, заказ мог быть оплачен другим способом.
            $this->assertOrderUnpaid($shopOrder);
        }

        return \Yii::$app->response->redirect($this->createPayment($shopOrder, $model));
    }

    protected function assertOrderUnpaid(ShopOrder $shopOrder)
    {
        if (!$shopOrder->refresh()) {
            throw new UserException('Заказ не найден.');
        }
        if ($shopOrder->paid_at) {
            throw new UserException('Заказ уже оплачен. Повторная оплата не требуется.');
        }
    }

    /**
     * @return Client
     */
    public function getClient()
    {
        $client = new Client();
        $client->setAuth($this->shop_id, $this->secret_key);

        return $client;
    }

    /**
     * Платёж из ЮKassa; null — такого платежа в этом магазине нет.
     *
     * @throws UserException если ответа нет: недоступность ЮKassa не значит, что платёж не пройдёт
     */
    protected function findPayment($paymentId)
    {
        try {
            return $this->getClient()->getPaymentInfo($paymentId);
        } catch (NotFoundException $e) {
            return null;
        } catch (\Throwable $e) {
            \Yii::error('Не удалось узнать состояние платежа '.$paymentId.': '.$e->getMessage(), self::class);
            throw new UserException('Не удалось проверить состояние оплаты. Повторите попытку позже.');
        }
    }

    /**
     * Метка счёта в платеже: по ней находится счёт, даже если он уже помнит другой платёж.
     */
    public static function billMetadata(ShopBill $bill)
    {
        return ['shop_bill_id' => (string)$bill->id, 'shop_bill_code' => (string)$bill->code];
    }

    /**
     * Все платежи, созданные по счёту.
     *
     * @return string[]
     */
    public static function billPaymentIds(ShopBill $bill)
    {
        $data = is_array($bill->external_data) ? $bill->external_data : [];
        $ids = isset($data['payments']) && is_array($data['payments']) ? $data['payments'] : [];
        if ($bill->external_id) {
            $ids[] = $bill->external_id;
        }

        return array_values(array_unique($ids));
    }

    /**
     * Проводит оплату счёта по платежу, полученному из API ЮKassa (не из тела уведомления).
     */
    public function settle(ShopBill $shopBill, $payment)
    {
        $paymentId = (string)$payment->getId();

        if ($payment->getStatus() == 'waiting_for_capture') {
            $this->getClient()->capturePayment([
                'amount' => [
                    'value'    => $payment->getAmount()->getValue(),
                    'currency' => $payment->getAmount()->getCurrency(),
                ],
            ], $paymentId, 'capture-'.$paymentId);
            return;
        }
        if ($payment->getStatus() != 'succeeded') {
            return;
        }

        $amount = (float)$payment->getAmount()->getValue();
        $db = ShopBill::getDb();
        $transaction = $db->beginTransaction();
        try {
            // Два уведомления об одном платеже могут прийти одновременно: счёт проводит только одно.
            $db->createCommand('SELECT [[id]] FROM '.ShopBill::tableName().' WHERE [[id]] = :id FOR UPDATE', [':id' => $shopBill->id])->queryScalar();
            $shopBill->refresh();

            if ($shopBill->paid_at) {
                $transaction->commit();
                if (!$this->isPaidBy($shopBill, $paymentId)) {
                    $this->reportProblem($shopBill, 'повторная оплата на '.$amount.' ₽, счёт уже был оплачен. Проверьте и верните лишнее', $paymentId);
                }
                return;
            }
            if ($shopBill->currency_code == 'RUB' && round($amount, 2) != round((float)$shopBill->amount, 2)) {
                $transaction->commit();
                $this->reportProblem($shopBill, 'оплачено '.$amount.' ₽, а в счёте '.(float)$shopBill->amount.' ₽. Счёт не отмечен оплаченным', $paymentId);
                return;
            }

            $ids = static::billPaymentIds($shopBill);
            $data = is_array($shopBill->external_data) ? $shopBill->external_data : [];
            $data['id'] = $paymentId;
            $data['status'] = 'succeeded';
            $data['payments'] = array_values(array_unique(array_merge($ids, [$paymentId])));
            $shopBill->external_id = $paymentId;
            $shopBill->external_data = $data;

            $shopPayment = new ShopPayment();
            $shopPayment->amount = $shopBill->amount;
            $shopPayment->currency_code = $shopBill->currency_code;
            $shopPayment->shop_pay_system_id = $shopBill->shop_pay_system_id;
            $shopPayment->cms_user_id = $shopBill->cms_user_id;
            $shopPayment->shop_order_id = $shopBill->shop_order_id;
            $shopPayment->external_id = $shopBill->external_id;
            $shopPayment->external_data = $shopBill->external_data;
            $shopPayment->external_name = $shopBill->external_name;
            $shopPayment->comment = $shopBill->description;
            if (!$shopPayment->save()) {
                throw new Exception("Не сохранился платеж: ".print_r($shopPayment->errors, true));
            }

            $shopBill->shop_payment_id = $shopPayment->id;
            $shopBill->paid_at = time();
            if (!$shopBill->save()) {
                throw new Exception("Не сохранился счет: ".print_r($shopBill->errors, true));
            }

            if ($shopOrder = $shopBill->shopOrder) {
                $shopOrder->paid_at = time();
                $shopOrder->save();
            }
            $transaction->commit();
        } catch (\Throwable $e) {
            if ($transaction->isActive) {
                $transaction->rollBack();
            }
            \Yii::error('Счёт №'.$shopBill->id.', платёж '.$paymentId.': '.$e->getMessage(), self::class);
            throw $e;
        }
    }

    /**
     * Счёт оплачен именно этим платежом. Старые счета помнят его только в external_id.
     */
    protected function isPaidBy(ShopBill $shopBill, $paymentId)
    {
        $shopPayment = $shopBill->shopPayment;

        return $shopPayment && $shopPayment->external_id ? $shopPayment->external_id == $paymentId : $shopBill->external_id == $paymentId;
    }

    /**
     * Деньги пришли, но сами по себе не проводятся: запись в журнал ошибок и уведомление администраторам.
     */
    protected function reportProblem(ShopBill $shopBill, $text, $paymentId)
    {
        \Yii::error('Счёт №'.$shopBill->id.', платёж '.$paymentId.': '.$text, self::class);
        try {
            $userIds = (new \yii\db\Query())->select('cms_user_id')->distinct()->from(\Yii::$app->authManager->assignmentTable)
                ->where(['item_name' => [\skeeks\cms\rbac\CmsManager::ROLE_ROOT, \skeeks\cms\rbac\CmsManager::ROLE_ADMIN]])->column();
            $target = $shopBill->shop_order_id ? 'заказ №'.$shopBill->shop_order_id : 'счёт №'.$shopBill->id;
            foreach ($userIds as $userId) {
                $notify = new \skeeks\cms\models\CmsWebNotify();
                $notify->cms_user_id = (int)$userId;
                $notify->name = mb_substr('ЮKassa, '.$target.': '.$text, 0, 255);
                $notify->save();
            }
        } catch (\Throwable $e) {
            \Yii::error('Не удалось уведомить администраторов: '.$e->getMessage(), self::class);
        }
    }

    /**
     * Создаёт платёж и возвращает адрес страницы оплаты.
     *
     * @return string
     */
    protected function createPayment(ShopOrder $shopOrder, ShopBill $model)
    {
        $yooKassa = $this;
        $money = $model->money->convertToCurrency("RUB");
        $returnUrl = $shopOrder->getUrl([], true);

        /**
         * Для чеков нужно указывать информацию о товарах
         * https://yookassa.ru/developers/api?lang=php#create_payment
         */
        $contact_phone = trim($shopOrder->contact_phone);
        $contact_email = trim($shopOrder->contact_email);

        $contact_name = $shopOrder->contact_first_name . " " . $shopOrder->contact_last_name;
        $receipt = [];
        if ($yooKassa->is_receipt) {
            if ($this->tax_system_code) {
                $receipt['tax_system_code'] = (int) $this->tax_system_code;
            }

            $receipt['customer'] = [
                'full_name' => trim($contact_name),
            ];

            if ($contact_email) {
                $receipt['customer']['email'] = $contact_email;
            }
            if ($contact_phone) {
                $receipt['customer']['phone'] = $contact_phone;
            }

            foreach ($shopOrder->shopOrderItems as $shopOrderItem) {
                $itemData = [];

                $itemData['description'] = StringHelper::substr($shopOrderItem->name, 0, 128);
                $itemData['quantity'] = (float)$shopOrderItem->quantity;
                $itemData['vat_code'] = 1; //todo: доработать этот момент
                $itemData['payment_mode'] = $this->payment_mode; //todo: доработать этот момент
                $itemData['payment_subject'] = "commodity"; //todo: доработать этот момент
                $itemData['amount'] = [
                    'value'    => $shopOrderItem->money->amount,
                    'currency' => 'RUB',
                ];

                $receipt['items'][] = $itemData;
            }

            /**
             * Стоимость доставки так же нужно добавить
             */
            if ((float)$shopOrder->moneyDelivery->amount > 0) {
                $itemData = [];
                $itemData['description'] = StringHelper::substr($shopOrder->shopDelivery->name, 0, 128);
                $itemData['quantity'] = 1;
                $itemData['vat_code'] = 1; //todo: доработать этот момент
                $itemData['payment_mode'] = $this->payment_mode; //todo: доработать этот момент
                $itemData['payment_subject'] = "service"; //todo: доработать этот момент
                $itemData['amount'] = [
                    'value'    => $shopOrder->moneyDelivery->amount,
                    'currency' => 'RUB',
                ];

                $receipt['items'][] = $itemData;
            }

            $totalCalcAmount = 0;
            foreach ($receipt['items'] as $itemData) {
                $totalCalcAmount = $totalCalcAmount + ($itemData['amount']['value'] * $itemData['quantity']);
            }

            $discount = 0;
            if ($totalCalcAmount > (float)$money->amount) {
                $discount = abs((float)$money->amount - $totalCalcAmount);
            }

            /**
             * Стоимость скидки
             */
            //todo: тут можно еще подумать, это временное решение
            if ($discount > 0) {
                $discountValue = $discount;
                foreach ($receipt['items'] as $key => $item) {
                    if ($discountValue == 0) {
                        break;
                    }
                    if ($item['amount']['value']) {
                        if ($item['amount']['value'] >= $discountValue) {
                            $item['amount']['value'] = $item['amount']['value'] - $discountValue;
                            $discountValue = 0;
                        } else {
                            $discountValue = $discountValue - $item['amount']['value'] +1;
                            $item['amount']['value'] = 1;
                        }
                    }

                    $receipt['items'][$key] = $item;
                }
            }
        }


        $request = [
            'receipt'      => $receipt,
            'amount'       => [
                'value'    => $money->amount,
                'currency' => 'RUB',
            ],
            'capture' => true,
            'confirmation' => [
                'type'       => 'redirect',
                'return_url' => $returnUrl,
            ],
            'description'  => 'Заказ №' . $shopOrder->id,
            'metadata'     => static::billMetadata($model),
        ];
        // Если ответ ЮKassa потерялся, повтор того же запроса вернёт тот же платёж, а не создаст второй.
        $ids = static::billPaymentIds($model);
        $payment = $this->getClient()->createPayment($request, sha1($this->shop_id.'|'.count($ids).'|'.json_encode($request)));

        \Yii::info('Создан платёж '.$payment->id.', счёт №'.$model->id, self::class);

        if (!$payment->id) {
            \Yii::error('Yandex kassa payment id not found', self::class);
            throw new Exception('Yandex kassa payment id not found');
        }

        $model->external_id = $payment->id;
        $model->external_data = [
            'id'           => $payment->id,
            'payments'     => array_values(array_unique(array_merge($ids, [$payment->id]))),
            'status'       => $payment->status,
            'created_at'   => $payment->created_at,
            'confirmation' => [
                'type'  => $payment->confirmation->type,
                'url'   => $payment->confirmation->getConfirmationUrl(),
            ],
        ];

        if (!$model->save()) {
            \Yii::error("Не удалось сохранить платеж: ".print_r($model->errors, true), self::class);
            throw new Exception("Не удалось сохранить платеж: ".print_r($model->errors, true));
        }

        return $payment->confirmation->getConfirmationUrl();
    }
}