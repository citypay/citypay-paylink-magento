<?php

namespace CityPay\Paylink\Test\Unit\Model\Paylink;

use CityPay\Paylink\Model\PaylinkTokenInformationManagement;
use Magento\Authorization\Model\UserContextInterface;
use Magento\Checkout\Model\Session;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Exception\AuthorizationException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\TestFramework\Unit\Helper\ObjectManager;
use Magento\Payment\Gateway\Http\TransferInterface;
use Magento\Quote\Api\Data\PaymentInterface;
use Magento\Sales\Api\Data\OrderAddressInterface;
use Magento\Sales\Api\Data\OrderPaymentInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;

class PaylinkCheckoutTokenTest extends TestCase
{
    private $service;
    private $checkout;
    private $requestPayment;
    private $user;
    private $repository;
    private $order;
    private $orderPayment;
    private $config;

    protected function setUp(): void
    {
        $this->checkout = $this->getMockBuilder(Session::class)
            ->disableOriginalConstructor()->addMethods(['getLastOrderId'])->getMock();
        $this->user = $this->createMock(UserContextInterface::class);
        $this->repository = $this->createMock(OrderRepositoryInterface::class);
        $this->repository->expects($this->never())->method('save');
        $this->order = $this->createMock(Order::class);
        $this->order->expects($this->never())->method('setStatus');
        $this->order->expects($this->never())->method('save');
        $this->orderPayment = $this->createMock(OrderPaymentInterface::class);
        $this->order->method('getPayment')->willReturn($this->orderPayment);
        $this->config = $this->createMock(ScopeConfigInterface::class);
        $store = $this->createStub(StoreInterface::class);
        $store->method('getId')->willReturn(1);
        $storeManager = $this->createStub(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturn($store);
        $this->requestPayment = $this->createStub(PaymentInterface::class);

        $arguments = (new ObjectManager($this))->getConstructArguments(PaylinkTokenInformationManagement::class, [
            'checkoutSession' => $this->checkout,
            'orderRepository' => $this->repository,
            'scopeConfig' => $this->config,
            'storeManager' => $storeManager,
            'userContext' => $this->user,
        ]);
        $this->service = $this->getMockBuilder(PaylinkTokenInformationManagement::class)
            ->setConstructorArgs(array_values($arguments))->onlyMethods(['createHttpRequest', 'processHttp'])->getMock();
    }

    private function configureStore(bool $active = true, string $mode = 'paylink'): void
    {
        $this->config->method('isSetFlag')->with('payment/citypay_gateway/active', ScopeInterface::SCOPE_STORE, 1)
            ->willReturn($active);
        $this->config->method('getValue')->willReturnMap([
            ['payment/citypay_gateway/payment_mode', ScopeInterface::SCOPE_STORE, 1, $mode],
        ]);
    }

    /**
     * @dataProvider acceptedOrders
     */
    public function testRequestsTokenForCheckoutOrder(bool $guest, array $additionalData, array $responses): void
    {
        $this->configureStore();
        $this->checkout->method('getLastOrderId')->willReturn('61');
        $this->requestPayment->method('getAdditionalData')->willReturn($additionalData);
        $this->repository->expects($this->exactly(count($responses)))->method('get')->with(61)->willReturn($this->order);
        $this->order->method('getCustomerIsGuest')->willReturn($guest);
        $this->order->method('getCustomerId')->willReturn($guest ? null : 7);
        $this->order->method('getStoreId')->willReturn(1);
        $this->order->method('getState')->willReturn(Order::STATE_PENDING_PAYMENT);
        $this->orderPayment->method('getMethod')->willReturn('citypay_gateway');
        $address = $this->createStub(OrderAddressInterface::class);
        $address->method('getStreet')->willReturn([]);
        $this->order->method('getBillingAddress')->willReturn($address);
        $this->order->method('getIncrementId')->willReturn('checkout-reference');
        $this->order->method('getGrandTotal')->willReturn('10.00');
        $this->user->method('getUserType')->willReturn(UserContextInterface::USER_TYPE_CUSTOMER);
        $this->user->method('getUserId')->willReturn(7);
        $transfer = $this->createStub(TransferInterface::class);
        $this->service->expects($this->exactly(count($responses)))->method('createHttpRequest')->with($this->callback(
            static function (array $request): bool {
                return $request['identifier'] === 'checkout-reference' && $request['amount'] === 1000;
            }
        ))->willReturn($transfer);
        $this->service->expects($this->exactly(count($responses)))->method('processHttp')->with($transfer)->willReturnOnConsecutiveCalls(...$responses);

        foreach ($responses as $expectedResponse) {
            $result = $guest ? $this->service->getGuestPaylinkToken($this->requestPayment)
                : $this->service->getPaylinkToken($this->requestPayment);
            self::assertSame($expectedResponse, $result);
        }
    }

    public static function acceptedOrders(): array
    {
        return [
            'guest storefront' => [true, ['orderId' => 61], ['gateway response']],
            'customer storefront' => [false, ['orderId' => '61'], ['gateway response']],
            'session selects order' => [true, [], ['gateway response']],
            'guest retries after transport failure' => [true, ['orderId' => 61], [false, 'gateway response']],
        ];
    }

    /**
     * @dataProvider rejectedOrders
     */
    public function testRejectsUnavailableCheckout(array $changes, bool $loadsOrder): void
    {
        $case = $changes + [
            'active' => true, 'mode' => 'paylink', 'sessionOrder' => 61, 'requestOrder' => 61,
            'guestRoute' => true, 'guestOrder' => true, 'owner' => null, 'store' => 1,
            'state' => Order::STATE_PENDING_PAYMENT, 'method' => 'citypay_gateway',
            'userType' => UserContextInterface::USER_TYPE_CUSTOMER, 'userId' => 7,
        ];
        $this->configureStore($case['active'], $case['mode']);
        $this->checkout->method('getLastOrderId')->willReturn($case['sessionOrder']);
        $this->requestPayment->method('getAdditionalData')->willReturn(['orderId' => $case['requestOrder']]);
        $this->user->method('getUserType')->willReturn($case['userType']);
        $this->user->method('getUserId')->willReturn($case['userId']);
        $lookup = $this->repository->expects($loadsOrder ? $this->once() : $this->never())->method('get')->with(61);
        if (!empty($case['missing'])) {
            $lookup->willThrowException(new NoSuchEntityException());
        } else {
            $lookup->willReturn($this->order);
        }
        $this->order->method('getCustomerIsGuest')->willReturn($case['guestOrder']);
        $this->order->method('getCustomerId')->willReturn($case['owner']);
        $this->order->method('getStoreId')->willReturn($case['store']);
        $this->order->method('getState')->willReturn($case['state']);
        $this->orderPayment->method('getMethod')->willReturn($case['method']);
        $this->order->expects($this->never())->method('getBillingAddress');
        $this->service->expects($this->never())->method('createHttpRequest');
        $this->service->expects($this->never())->method('processHttp');
        $this->expectException(AuthorizationException::class);
        $this->expectExceptionMessage('CityPay checkout is unavailable for this order.');
        if ($case['guestRoute']) {
            $this->service->getGuestPaylinkToken($this->requestPayment);
        } else {
            $this->service->getPaylinkToken($this->requestPayment);
        }
    }

    public static function rejectedOrders(): array
    {
        return [
            'no checkout order' => [['sessionOrder' => null], false],
            'different checkout' => [['requestOrder' => 62], false],
            'malformed reference' => [['requestOrder' => [61]], false],
            'missing session order' => [['missing' => true], true],
            'guest route for customer order' => [['guestOrder' => false, 'owner' => 7], true],
            'customer route for guest order' => [['guestRoute' => false], true],
            'different customer' => [['guestRoute' => false, 'guestOrder' => false, 'owner' => 8], true],
            'non-customer identity' => [['guestRoute' => false, 'userType' => UserContextInterface::USER_TYPE_ADMIN], false],
            'customer identity missing' => [['guestRoute' => false, 'userId' => null], false],
            'other store' => [['store' => 2], true],
            'other payment method' => [['method' => 'checkmo'], true],
            'retry after processing' => [['state' => Order::STATE_PROCESSING], true],
            'Elements mode' => [['mode' => 'elements'], false],
            'method disabled' => [['active' => false], false],
        ];
    }
}
