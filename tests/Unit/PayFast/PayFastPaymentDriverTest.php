<?php

namespace Tests\Unit\PayFast;

use Tests\TestCase;
use App\Models\GatewayType;
use App\Models\PaymentType;
use App\PaymentDrivers\PayFast\PayFastPaymentDriver;

class PayFastPaymentDriverTest extends TestCase
{
    /** @test */
    public function it_maps_gateway_types_to_the_expected_payfast_method()
    {
        $this->assertSame('cc', PayFastPaymentDriver::getPayfastMethodForGatewayType(GatewayType::PAYFAST_CREDIT_CARD));
        $this->assertSame('eft', PayFastPaymentDriver::getPayfastMethodForGatewayType(GatewayType::PAYFAST_INSTANT_EFT));
        $this->assertSame('wallet', PayFastPaymentDriver::getPayfastMethodForGatewayType(GatewayType::PAYFAST_MOBILE_WALLET));
        $this->assertSame('scode', PayFastPaymentDriver::getPayfastMethodForGatewayType(GatewayType::PAYFAST_SCODE));
    }

    /** @test */
    public function it_reconstructs_gateway_types_from_payfast_method_values()
    {
        $this->assertSame(GatewayType::PAYFAST_CREDIT_CARD, PayFastPaymentDriver::getGatewayTypeFromPayfastMethod('cc'));
        $this->assertSame(GatewayType::PAYFAST_INSTANT_EFT, PayFastPaymentDriver::getGatewayTypeFromPayfastMethod('eft'));
        $this->assertSame(GatewayType::PAYFAST_MOBILE_WALLET, PayFastPaymentDriver::getGatewayTypeFromPayfastMethod('wallet'));
        $this->assertSame(GatewayType::PAYFAST_SCODE, PayFastPaymentDriver::getGatewayTypeFromPayfastMethod('scode'));
    }

    /** @test */
    public function it_assigns_the_right_payment_type_to_each_gateway_type()
    {
        $this->assertSame(PaymentType::CREDIT_CARD_OTHER, PayFastPaymentDriver::getPaymentTypeForGatewayType(GatewayType::PAYFAST_CREDIT_CARD));
        $this->assertSame(PaymentType::BANK_TRANSFER, PayFastPaymentDriver::getPaymentTypeForGatewayType(GatewayType::PAYFAST_INSTANT_EFT));
        $this->assertSame(PaymentType::CASH_APP, PayFastPaymentDriver::getPaymentTypeForGatewayType(GatewayType::PAYFAST_MOBILE_WALLET));
        $this->assertSame(PaymentType::PAY_LATER, PayFastPaymentDriver::getPaymentTypeForGatewayType(GatewayType::PAYFAST_SCODE));
    }
}
