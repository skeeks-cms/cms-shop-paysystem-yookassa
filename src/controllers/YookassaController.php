<?php
/**
 * @link https://cms.skeeks.com/
 * @copyright Copyright (c) 2010 SkeekS
 * @license https://cms.skeeks.com/license/
 * @author Semenov Alexander <semenov@skeeks.com>
 */

namespace skeeks\cms\shop\yookassa\controllers;

use skeeks\cms\shop\models\ShopBill;
use skeeks\cms\shop\yookassa\YookassaPaysystemHandler;
use yii\helpers\ArrayHelper;
use yii\web\Controller;

/**
 * @author Semenov Alexander <semenov@skeeks.com>
 */
class YookassaController extends Controller
{

    /**
     * @var bool
     */
    public $enableCsrfValidation = false;


    /**
     *
     * Адрес для http уведомлений
     *
     * @return string|\yii\web\Response
     * @throws \YooKassa\Common\Exceptions\ApiException
     * @throws \YooKassa\Common\Exceptions\BadApiRequestException
     * @throws \YooKassa\Common\Exceptions\ExtensionNotFoundException
     * @throws \YooKassa\Common\Exceptions\ForbiddenException
     * @throws \YooKassa\Common\Exceptions\InternalServerError
     * @throws \YooKassa\Common\Exceptions\NotFoundException
     * @throws \YooKassa\Common\Exceptions\ResponseProcessingException
     * @throws \YooKassa\Common\Exceptions\TooManyRequestsException
     * @throws \YooKassa\Common\Exceptions\UnauthorizedException
     */
    public function actionPaymentListener()
    {
        $data = json_decode(\Yii::$app->request->rawBody, true);
        $data = is_array($data) ? $data : [];
        $event = (string)ArrayHelper::getValue($data, 'event');
        $paymentId = ArrayHelper::getValue($data, 'object.id');

        if (!is_string($paymentId) || $paymentId === '' || ($event !== '' && strpos($event, 'payment.') !== 0)) {
            // Возвраты и прочие события сайт не обрабатывает.
            return "Ok";
        }
        \Yii::info('Уведомление '.$event.', платёж '.$paymentId, self::class);

        $shopBill = $this->findBill($paymentId, ArrayHelper::getValue($data, 'object.metadata'));
        if (!$shopBill) {
            // Счёт-ссылка из кабинета ЮKassa, касса или другой сайт того же магазина: ошибка заставила бы ЮKassa
            // сутки повторять уведомление.
            \Yii::info('Платёж '.$paymentId.' создан не этим сайтом', self::class);
            return "Ok";
        }

        /** @var YookassaPaysystemHandler $yooKassa */
        $yooKassa = $shopBill->shopPaySystem->handler;
        if ($shopBill->paid_at && $shopBill->external_id === $paymentId) {
            return "Ok";
        }

        // Телу уведомления не доверяем: состояние, сумма и метка счёта — только из API.
        $payment = $yooKassa->getClient()->getPaymentInfo($paymentId);
        if ($shopBill->external_id !== $paymentId && !$this->isMarked($shopBill, $payment->getMetadata() ? $payment->getMetadata()->toArray() : null)) {
            \Yii::error('Метка счёта №'.$shopBill->id.' не совпадает с платежом '.$paymentId, self::class);
            return "Ok";
        }
        $yooKassa->settle($shopBill, $payment);

        return "Ok";
    }

    /**
     * Счёт платежа: по номеру последнего платежа, иначе по метке (покупатель оплатил предыдущий платёж этого счёта).
     *
     * @return ShopBill|null
     */
    protected function findBill($paymentId, $metadata)
    {
        $shopBill = ShopBill::find()->andWhere(['external_id' => $paymentId])->one();
        if (!$shopBill && is_array($metadata) && isset($metadata['shop_bill_id']) && is_scalar($metadata['shop_bill_id'])) {
            $shopBill = ShopBill::findOne((int)$metadata['shop_bill_id']);
            if ($shopBill && !$this->isMarked($shopBill, $metadata)) {
                $shopBill = null;
            }
        }

        return $shopBill && $shopBill->shopPaySystem && $shopBill->shopPaySystem->handler instanceof YookassaPaysystemHandler ? $shopBill : null;
    }

    protected function isMarked(ShopBill $shopBill, $metadata)
    {
        return is_array($metadata) && (string)$shopBill->code !== ''
            && isset($metadata['shop_bill_id'], $metadata['shop_bill_code'])
            && (int)$metadata['shop_bill_id'] === (int)$shopBill->id
            && is_string($metadata['shop_bill_code']) && hash_equals((string)$shopBill->code, $metadata['shop_bill_code']);
    }
}
