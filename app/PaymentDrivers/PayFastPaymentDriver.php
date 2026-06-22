<?php

/**
 * Invoice Ninja (https://invoiceninja.com).
 *
 * @link https://github.com/invoiceninja/invoiceninja source repository
 *
 * @copyright Copyright (c) 2026. Invoice Ninja LLC (https://invoiceninja.com)
 *
 * @license https://www.elastic.co/licensing/elastic-license
 */

namespace App\PaymentDrivers;

use App\Models\Payment;
use App\Models\SystemLog;
use App\Models\GatewayType;
use App\Models\PaymentType;
use App\Models\PaymentHash;
use Illuminate\Http\Request;
use App\Utils\Traits\MakesHash;
use App\Models\ClientGatewayToken;
use App\PaymentDrivers\PayFast\Token;
use Illuminate\Support\Facades\Cache;
use App\PaymentDrivers\PayFast\CreditCard;
use App\PaymentDrivers\PayFast\PaymentCompletedWebhook;
use App\Http\Requests\Payments\PaymentNotificationWebhookRequest;

/**
 * PayFast driver supporting all PayFast checkout options.
 *
 * Supported PayFast methods:
 *   - GatewayType::PAYFAST_CREDIT_CARD => cc
 *   - GatewayType::PAYFAST_INSTANT_EFT => eft
 *   - GatewayType::PAYFAST_MOBILE_WALLET => wallet
 *   - GatewayType::PAYFAST_SCODE => scode
 *
 * Multiple PayFast gateway types are mapped here. To add new PayFast
 * methods:
 *   1. Define a GatewayType constant.
 *   2. Register it in the $methods map.
 *   3. Extend PAYFAST_METHOD_MAP and PAYFAST_PAYMENT_TYPE_MAP.
 *   4. Wire the gateway type into the UI and webhook handling.
 */
class PayFastPaymentDriver extends BaseDriver
{
    use MakesHash;

    public $refundable = false; //does this gateway support refunds?

    public $token_billing = true; //does this gateway support token billing?

    public $can_authorise_credit_card = true; //does this gateway support authorizations?

    public $payfast; //initialized gateway

    public $payment_method; //initialized payment method

    public ?int $payment_method_id = null;

    public static $methods = [
        GatewayType::PAYFAST_CREDIT_CARD => CreditCard::class,
        GatewayType::PAYFAST_INSTANT_EFT => CreditCard::class,
        GatewayType::PAYFAST_MOBILE_WALLET => CreditCard::class,
        GatewayType::PAYFAST_SCODE => CreditCard::class,
    ];

    protected const PAYFAST_METHOD_MAP = [
        GatewayType::PAYFAST_CREDIT_CARD => 'cc',
        GatewayType::PAYFAST_INSTANT_EFT => 'eft',
        GatewayType::PAYFAST_MOBILE_WALLET => 'wallet',
        GatewayType::PAYFAST_SCODE => 'scode',
    ];

    protected const PAYFAST_PAYMENT_TYPE_MAP = [
        GatewayType::PAYFAST_CREDIT_CARD => PaymentType::CREDIT_CARD_OTHER,
        GatewayType::PAYFAST_INSTANT_EFT => PaymentType::BANK_TRANSFER,
        GatewayType::PAYFAST_MOBILE_WALLET => PaymentType::CASH_APP,
        GatewayType::PAYFAST_SCODE => PaymentType::PAY_LATER,
    ];

    public const SYSTEM_LOG_TYPE = SystemLog::TYPE_PAYFAST;

    //developer resources
    //https://sandbox.payfast.co.za/

    public function gatewayTypes(): array
    {
        $types = [];

        if ($this->client->currency()->code === 'ZAR') {
            $types[] = GatewayType::PAYFAST_CREDIT_CARD;
            $types[] = GatewayType::PAYFAST_INSTANT_EFT;
            $types[] = GatewayType::PAYFAST_MOBILE_WALLET;
            $types[] = GatewayType::PAYFAST_SCODE;
        }

        return $types;
    }

    public function endpointUrl()
    {
        if ($this->company_gateway->getConfigField('testMode')) {
            return 'https://sandbox.payfast.co.za/eng/process';
        }

        return 'https://www.payfast.co.za/eng/process';
    }

    public function init()
    {
        return $this;
    }

    public function setPaymentMethod($payment_method_id)
    {
        $method_id = $payment_method_id ?? GatewayType::PAYFAST_CREDIT_CARD;

        if (! isset(self::$methods[$method_id])) {
            $method_id = GatewayType::PAYFAST_CREDIT_CARD;
        }

        $this->payment_method_id = $method_id;
        $class = self::$methods[$method_id];
        $this->payment_method = new $class($this);
        $this->payment_method->setPaymentMethod(self::getPayfastMethodForGatewayType($method_id));

        return $this;
    }

    public static function getPayfastMethodForGatewayType(int $gateway_type_id): ?string
    {
        return self::PAYFAST_METHOD_MAP[$gateway_type_id] ?? null;
    }

    public static function getGatewayTypeFromPayfastMethod(?string $method): int
    {
        $map = array_flip(self::PAYFAST_METHOD_MAP);

        if (! $method) {
            return GatewayType::PAYFAST_CREDIT_CARD;
        }

        return $map[$method] ?? GatewayType::PAYFAST_CREDIT_CARD;
    }

    public static function getPaymentTypeForGatewayType(int $gateway_type_id): int
    {
        return self::PAYFAST_PAYMENT_TYPE_MAP[$gateway_type_id] ?? PaymentType::CREDIT_CARD_OTHER;
    }

    public function setPaymentHash(PaymentHash $payment_hash)
    {
        parent::setPaymentHash($payment_hash);

        if ($this->payment_method_id) {
            $payment_hash->withData('gateway_type_id', $this->payment_method_id);
        }

        return $this;
    }

    public function authorizeView(array $data)
    {
        return $this->payment_method->authorizeView($data);
    }

    public function authorizeResponse($request)
    {
        return $this->payment_method->authorizeResponse($request);
    }

    public function processPaymentView(array $data)
    {
        return $this->payment_method->paymentView($data);  //this is your custom implementation from here
    }

    public function processPaymentResponse($request)
    {
        return $this->payment_method->paymentResponse($request); //this is your custom implementation from here
    }

    public function refund(Payment $payment, $amount, $return_client_response = false)
    {
        return false;
    }

    public function tokenBilling(ClientGatewayToken $cgt, PaymentHash $payment_hash)
    {
        return (new Token($this))->tokenBilling($cgt, $payment_hash);
    }

    public function generateTokenSignature($data)
    {
        $fields = [];

        $keys = [
            'merchant-id',
            'version',
            'timestamp',
            'amount',
            'item_name',
            'item_description',
            'itn',
            'm_payment_id',
            'cc_css',
            'split_payment',
        ];

        foreach ($keys as $key) {
            if (! empty($data[$key])) {
                $fields[$key] = $data[$key];
            }
        }

        if ($this->company_gateway->getConfigField('passphrase')) {
            $fields['passphrase'] = $this->company_gateway->getConfigField('passphrase');
        }

        return md5(http_build_query($fields));
    }

    public function generateSignature($data)
    {
        $fields = [];

        // specific order required by PayFast
        // @see https://developers.payfast.co.za/documentation/#checkout-page
        foreach (['merchant_id', 'merchant_key', 'return_url', 'cancel_url', 'notify_url', 'name_first',
            'name_last', 'email_address', 'cell_number',
            /**
             * Transaction Details
             */
            'm_payment_id', 'amount', 'item_name', 'item_description',
            /**
             * Custom return data
             */
            'custom_int1', 'custom_int2', 'custom_int3', 'custom_int4', 'custom_int5',
            'custom_str1', 'custom_str2', 'custom_str3', 'custom_str4', 'custom_str5',
            /**
             * Email confirmation
             */
            'email_confirmation', 'confirmation_address',
            /**
             * Payment Method
             */
            'payment_method',
            /**
             * Subscriptions
             */
            'subscription_type', 'billing_date', 'recurring_amount', 'frequency', 'cycles',
            /**
             * Passphrase for md5 signature generation
             */
            'passphrase', ] as $key) {
            if (! empty($data[$key])) {
                $fields[$key] = $data[$key];
            }
        }

        nlog(http_build_query($fields));

        return md5(http_build_query($fields));
    }



    /**
     * Verify the PayFast ITN signature.
     *
     * Must be built from the raw POST body — ConvertEmptyStringsToNull turns
     * PayFast's empty ITN fields into null, and http_build_query drops nulls,
     * so $request->all() would produce a string missing keys PayFast included.
     */
    private function verifyItnSignature(array $data, string $passphrase): bool
    {
        $sig = $data['signature'] ?? '';
        unset($data['signature']);

        $query = http_build_query($data);
        if ($passphrase !== '') {
            $query .= '&passphrase=' . urlencode($passphrase);
        }

        return hash_equals(md5($query), $sig);
    }

    public function processWebhookRequest(PaymentNotificationWebhookRequest $request, ?Payment $payment = null)
    {
        parse_str($request->getContent(), $data);

        $passphrase = $this->company_gateway->getConfigField('passphrase') ?? '';

        if (strlen($passphrase) > 0 && ! $this->verifyItnSignature($data, $passphrase)) {
            return response()->json(['error' => 'Invalid Webhook Signature'], 400);
        }

        if (array_key_exists('pf_payment_id', $data) && strlen($data['pf_payment_id']) > 1) {
            PaymentCompletedWebhook::dispatch($data, $request->company_key, $this->company_gateway->id);
            return;
        }

        if (array_key_exists('m_payment_id', $data)) {
            $hash = Cache::get($data['m_payment_id']);

            switch ($hash) {
                case 'cc_auth':
                    $this->setPaymentMethod(GatewayType::PAYFAST_CREDIT_CARD)
                         ->authorizeResponse($request);

                    return response()->json([], 200);


                default:
                    $payment_hash = PaymentHash::where('hash', $data['m_payment_id'])->first();

<<<<<<< Updated upstream
                    $payment_hash = PaymentHash::where('hash', $data['m_payment_id'])->first();

                    $this->setPaymentMethod(GatewayType::CREDIT_CARD)
                            ->setPaymentHash($payment_hash)
                            ->processPaymentResponse($request);

=======
                    if (! $payment_hash) {
                        return response()->json([], 200);
                    }

                    $gateway_type_id = optional($payment_hash->data)->gateway_type_id ?? null;
                    $gateway_type_id = $gateway_type_id ?: self::getGatewayTypeFromPayfastMethod($data['payment_method'] ?? null);

                    $this->setPaymentMethod($gateway_type_id)
                         ->setPaymentHash($payment_hash)
                         ->processPaymentResponse($request);

>>>>>>> Stashed changes
                    return response()->json([], 200);

            }
        }

        return response()->json([], 200);
    }
}
