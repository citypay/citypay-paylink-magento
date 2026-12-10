<?php
/**
 * Copyright © Magento, Inc. All rights reserved.
 * See COPYING.txt for license details.
 */

namespace CityPay\Paylink\Model;

use CityPay\Paylink\Model\Adminhtml\Source\PaymentMode;
use Magento\Authorization\Model\UserContextInterface;
use Magento\Framework\Exception\AuthorizationException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Webapi\Rest\Request as RestRequest;
use Magento\Payment\Gateway\Http\TransferInterface;
use Magento\Quote\Api\Data\PaymentInterface;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Model\Order;
use Magento\Store\Model\ScopeInterface;

/**
 * Payment information management
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 */
class PaylinkTokenInformationManagement implements \CityPay\Paylink\Api\PaylinkTokenInformationManagementInterface2
{
    private const PAYLINK_TRANSACTION_KEY = 'citypay_paylink_processed_transaction';


    /**
     * @var \Magento\Checkout\Model\Session
     */
    protected $checkoutSession;

    protected $_logger;
    /**
     * @var \Magento\Quote\Api\BillingAddressManagementInterface
     * @deprecated 100.1.0 This call was substituted to eliminate extra quote::save call
     */
    protected $billingAddressManagement;

    /**
     * @var \Psr\Log\LoggerInterface
     */
    private $logger;

    /**
     * @var \Magento\Quote\Api\CartRepositoryInterface
     */
    //private $cartRepository;

    /**
     * @var \Magento\Sales\Api\OrderRepositoryInterface $orderRepository
     */
    private $orderRepository;

    /**
     * @var \Magento\Payment\Gateway\Http\TransferBuilder $transferBuilder
     */
    private $transferBuilder;

    /**
     * @var \Magento\Framework\App\Config\ScopeConfigInterface $scopeConfig
     */
    private $scopeConfig;

    /**
     * @var \Magento\Framework\Webapi\Rest\Request
     */
    protected $_request;

    /**
     * @var \Magento\Framework\Stdlib\CookieManagerInterface
     */
    protected $_cookieManager;

    /**
     * @var \Magento\Store\Model\StoreManagerInterface
     */
    protected $_storeManager;

    /**
     * @var \Magento\Framework\Api\SearchCriteriaBuilder
     */
    protected $searchCriteriaBuilder;

    /**
     * @var UrlInterface $urlBuilder
     */
    protected $urlBuilder;

    private $licence_key;

    private $productMetadata;

    private $version;

    private $userContext;

    /**
     * @param \Magento\Checkout\Model\Session $checkoutSession
     * @param \Magento\Quote\Api\BillingAddressManagementInterface $billingAddressManagement
     * @param \Magento\Quote\Api\PaymentMethodManagementInterface $paymentMethodManagement
     * @param \Magento\Sales\Api\OrderRepositoryInterface $orderRepository ,
     * @param \Magento\Framework\Api\SearchCriteriaBuilder $searchCriteriaBuilder
     * @param \Magento\Payment\Gateway\Http\TransferBuilder $transferBuilder ,
     * @param \Magento\Framework\App\Config\ScopeConfigInterface $scopeConfig ,
     * @param \Psr\Log\LoggerInterface $logger ,
     * @param RestRequest $request ,
     * @param \Magento\Framework\Stdlib\CookieManagerInterface $cookieManager ,
     * @param \Magento\Store\Model\StoreManagerInterface $storeManager ,
     * @param \Magento\Framework\UrlInterface $urlBuilder
     * @param \Magento\Framework\App\ProductMetadataInterface $productMetadata
     * @param UserContextInterface $userContext
     * @codeCoverageIgnore
     */
    public function __construct(
        \Magento\Checkout\Model\Session $checkoutSession,
        \Magento\Quote\Api\BillingAddressManagementInterface $billingAddressManagement,
        \Magento\Sales\Api\OrderRepositoryInterface $orderRepository,
        \Magento\Framework\Api\SearchCriteriaBuilder $searchCriteriaBuilder,
        \Magento\Payment\Gateway\Http\TransferBuilder $transferBuilder,
        \Magento\Framework\App\Config\ScopeConfigInterface $scopeConfig,
        \Psr\Log\LoggerInterface $logger,
        RestRequest $request,
        \Magento\Framework\Stdlib\CookieManagerInterface $cookieManager,
        \Magento\Store\Model\StoreManagerInterface $storeManager,
        \Magento\Framework\UrlInterface $urlBuilder,
        \Magento\Framework\App\ProductMetadataInterface $productMetadata,
        UserContextInterface $userContext
    )
    {
        $this->userContext = $userContext;
        $this->checkoutSession = $checkoutSession;
        $this->billingAddressManagement = $billingAddressManagement;
        $this->orderRepository = $orderRepository;
        $this->searchCriteriaBuilder = $searchCriteriaBuilder;
        $this->transferBuilder = $transferBuilder;
        $this->scopeConfig = $scopeConfig;
        $this->logger = $logger;
        $this->_request = $request;
        $this->_cookieManager = $cookieManager;
        $this->_storeManager = $storeManager;
        $this->urlBuilder = $urlBuilder;
        $this->productMetadata = $productMetadata;

        try {
            $string = file_get_contents(__DIR__ . "/../composer.json");
            $j = json_decode($string, true);
            $this->version = $j["name"] . ':' . $j["version"];
        } catch (\Exception $e) {
            $this->version = "Unknown";
        }

    }

    /**
     * @inheritdoc
     */
    public function getPaylinkToken(PaymentInterface $paymentMethod)
    {
        $customerId = (int) $this->userContext->getUserId();
        if ($this->userContext->getUserType() !== UserContextInterface::USER_TYPE_CUSTOMER || $customerId <= 0) {
            throw $this->checkoutUnavailable();
        }

        return $this->createCheckoutToken($paymentMethod, $customerId);
    }

    public function getGuestPaylinkToken(PaymentInterface $paymentMethod)
    {
        return $this->createCheckoutToken($paymentMethod, null);
    }

    private function createCheckoutToken(PaymentInterface $paymentMethod, ?int $customerId)
    {
        $storeId = $this->_storeManager->getStore()->getId();
        if (!$this->scopeConfig->isSetFlag('payment/citypay_gateway/active', ScopeInterface::SCOPE_STORE, $storeId)
            || $this->scopeConfig->getValue('payment/citypay_gateway/payment_mode', ScopeInterface::SCOPE_STORE, $storeId)
                !== PaymentMode::PAYLINK
        ) {
            throw $this->checkoutUnavailable();
        }

        $sessionOrderId = (int) $this->checkoutSession->getLastOrderId();
        $additionalData = $paymentMethod->getAdditionalData() ?? [];
        if ($sessionOrderId <= 0 || !is_array($additionalData)) {
            throw $this->checkoutUnavailable();
        }

        // The storefront order ID must agree with the order Magento recorded at placement.
        if (array_key_exists('orderId', $additionalData)
            && !in_array($additionalData['orderId'], [$sessionOrderId, (string) $sessionOrderId], true)
        ) {
            throw $this->checkoutUnavailable();
        }

        try {
            $order = $this->orderRepository->get($sessionOrderId);
        } catch (NoSuchEntityException $exception) {
            throw $this->checkoutUnavailable();
        }

        $ownsOrder = $customerId === null
            ? $order->getCustomerIsGuest() && !$order->getCustomerId()
            : !$order->getCustomerIsGuest() && (int) $order->getCustomerId() === $customerId;

        if (!$ownsOrder || (int) $order->getStoreId() !== (int) $storeId
            || $order->getState() !== Order::STATE_PENDING_PAYMENT
            || !$order->getPayment() || $order->getPayment()->getMethod() !== 'citypay_gateway'
        ) {
            throw $this->checkoutUnavailable();
        }

        $transfer = $this->createHttpRequest($this->buildPaylinkRequest($order));
        return $this->processHttp($transfer);
    }

    private function checkoutUnavailable(): AuthorizationException
    {
        return new AuthorizationException(__('CityPay checkout is unavailable for this order.'));
    }

    /**
     * @param $postback_data
     * @return bool
     * @throws \UnexpectedValueException
     */
    public function validatePostbackDigest($postback_data)
    {
        $this->logger->debug('CityPay:Paylink:validatePostbackDigest');

        $authcode = property_exists($postback_data, 'authcode') ? $postback_data->authcode : "";
        $hash_src = $authcode .
            $postback_data->amount .
            $postback_data->errorcode .
            $postback_data->merchantid .
            $postback_data->transno .
            $postback_data->identifier .
            $this->licence_key;

        $check = base64_encode(hash('sha256', $hash_src, true));

        if (strcmp($postback_data->sha256, $check) != 0) {
            $this->logger->info('Digest mismatch');
            throw new \UnexpectedValueException('Digest mismatch');
        }
        return true;

    }

    private function findOrder($identifier)
    {
        $searchCriteria = $this->searchCriteriaBuilder->addFilter('increment_id', $identifier, 'eq')->create();
        $searchResult = $this->orderRepository->getList($searchCriteria);
        $order = null;
        if ($searchResult != null) {
            $searchItems = $searchResult->getItems();
            foreach ($searchItems as $item) {
                $arrItems['items'][] = $item->getData();
            }
            if (sizeof($searchItems) == 1) {
                $order = $searchItems[key($searchItems)];
            }
        } else {
            $this->logger->info('search result not found');
        }
        return $order;
    }

    /**
     * @inheritdoc
     */
    public function processPaylinkPostback()
    {
        $this->logger->debug('CityPay:Paylink:processPaylinkPostback Start');
        try {

            $postbackString = $this->_request->getContent();
            $postbackData = json_decode($postbackString);

            $path = 'payment/citypay_gateway/licencekey';
            $this->licence_key = $this->scopeConfig->getValue($path, \Magento\Store\Model\ScopeInterface::SCOPE_STORE);

            if ($this->validatePostbackDigest($postbackData)) {

                $identifier = $postbackData->identifier;
                $transno = trim((string) $postbackData->transno);

                if (!preg_match('/^[0-9]+$/', $transno) || (int) $transno <= 0) {
                    throw new \UnexpectedValueException('Invalid CityPay Paylink transaction number.');
                }

                $amountAuthd = $postbackData->amount / 100.0;
                $order = $this->findOrder($identifier);
                $payment = $order->getPayment(); #OrderPaymentInterface

                $order_status = $order->getStatus();
                $order_state = $order->getState();
                $authorised = filter_var(
                    $postbackData->authorised ?? false,
                    FILTER_VALIDATE_BOOLEAN
                );
                $registeredTransaction = (string) $payment->getAdditionalInformation(
                    self::PAYLINK_TRANSACTION_KEY
                );
                $postbackAction = $this->determinePostbackAction(
                    $authorised,
                    (string) $order_state,
                    (string) $order_status,
                    $registeredTransaction,
                    $transno
                );

                if ($postbackAction === 'duplicate') {
                    $this->logger->info(
                        'Ignoring duplicate successful Paylink postback.',
                        ['orderId' => $order->getEntityId(), 'transactionNumber' => $transno]
                    );
                    return;
                }

                if ($postbackAction === 'conflict') {
                    throw new \UnexpectedValueException(
                        'A different Paylink transaction is already registered for this order.'
                    );
                }

                if ($postbackAction === 'ignore_decline') {
                    $this->logger->warning(
                        'Ignoring unsuccessful Paylink postback for an order that is not awaiting payment.',
                        ['orderId' => $order->getEntityId(), 'transactionNumber' => $transno]
                    );
                    return;
                }

                if ($postbackAction === 'authorise') {
                    $payment->setTransactionId($transno);
                    $payment->setIsTransactionClosed(false);
                    $payment->registerAuthorizationNotification($amountAuthd);
                    $payment->setAdditionalInformation(
                        self::PAYLINK_TRANSACTION_KEY,
                        $transno
                    );
                    # open for settlement, assigned to a batch or settled
                    $this->logger->info('Transaction authorised');

                    if ($postbackData->status == 'O' || $postbackData->status == 'A' || $postbackData->status == 'S') {
                        $this->logger->info('Transaction captured');
                        $payment->registerCaptureNotification($amountAuthd);
                    }

                    // Handle suspected fraud promotion. This ensures your order flow transitions appropriately after a successful payment
                    if (in_array($order->getStatus(), ['fraud', 'pending_payment'])) {
                        $order->setState(\Magento\Sales\Model\Order::STATE_PROCESSING)
                            ->setStatus(\Magento\Sales\Model\Order::STATE_PROCESSING);
                        $this->logger->info('Order status set to processing after successful payment.');
                    }

                    if (!$order->getEmailSent()) {
                        $this->logger->debug('Store ID: ' . $order->getStoreId());
                        $this->logger->debug(
                            'Template ID: '
                            . $this->scopeConfig->getValue(
                                'sales_email/order/template',
                                \Magento\Store\Model\ScopeInterface::SCOPE_STORE,
                                $order->getStoreId()
                            )
                        );

                        /** @var \Magento\Sales\Model\Order\Email\Sender\OrderSender $orderSender */
                        $orderSender = \Magento\Framework\App\ObjectManager::getInstance()
                            ->create(\Magento\Sales\Model\Order\Email\Sender\OrderSender::class);

                        // force Magento to allow sending regardless of Stores→Sales Emails→Enabled
                        $order->setCanSendNewEmailFlag(true);

                        // clear any stale “already sent” marker
                        $order->setEmailSent(false);

                        $this->logger->debug('sales_email/order/enabled = '
                            . $this->scopeConfig->getValue(
                                'sales_email/order/enabled',
                                \Magento\Store\Model\ScopeInterface::SCOPE_STORE,
                                $order->getStoreId()
                            )
                        );

                        // The “force send” flag value:
                        $this->logger->debug('canSendNewEmailFlag = '
                            . ($order->getCanSendNewEmailFlag() ? 'true' : 'false')
                        );

                        // The “already sent” flag:
                        $this->logger->debug('emailSent = '
                            . ($order->getEmailSent() ? 'true' : 'false')
                        );

                        // The async setting:
                        $this->logger->debug('sales_email/order/asynchronous_sending = '
                            . $this->scopeConfig->getValue(
                                'sales_email/order/asynchronous_sending',
                                \Magento\Store\Model\ScopeInterface::SCOPE_STORE,
                                $order->getStoreId()
                            )
                        );

                        // force a synchronous sending (bypass async/cron entirely)
                        try {
                            $sent = $orderSender->send($order,true);
                            if ($sent) {
                                $this->logger->info(
                                    'Order confirmation email SENT for order '
                                    . $order->getIncrementId()
                                );
                            } else {
                                $this->logger->warning(
                                    'OrderSender::send() returned FALSE for order '
                                    . $order->getIncrementId()
                                );
                            }
                        } catch (\Throwable $e) {
                            $this->logger->error(
                                'Exception while sending order email for #'
                                . $order->getIncrementId()
                                . ': ' . $e->getMessage()
                            );
                        }
                    }

                } else {
                    $this->logger->info('Order cancelled due to transaction not being authorised');
                    $orderState = Order::STATE_CANCELED;
                    $order->setState($orderState)->setStatus($orderState);
                }
                $order->addCommentToStatusHistory(sprintf('<span>CityPay Paylink *%s* transaction |<br/> Result: %s |<br/> Card: %s |<br/> TransNo: %d |<br/> AuthCode: %s |<br/> AuthResult: %s |<br/> AVS: %s |<br/> CSC: %s |<br/> Status: %s </span>',
                    $postbackData->mode,
                    (isset($postbackData->errorcode) ? $postbackData->errorcode  : "-") . ':' . (isset($postbackData->errormessage) ? $postbackData->errormessage  : ""),
                    isset($postbackData->maskedPan) ? $postbackData->maskedPan : "-",
                    $transno,
                    isset($postbackData->authcode) ? $postbackData->authcode : "-",
                    isset($postbackData->authenticationResult) ? $postbackData->authenticationResult : "-",
                    isset($postbackData->AVSResponse) ? $postbackData->AVSResponse : "-",
                    isset($postbackData->CSCResponse) ? $postbackData->CSCResponse : "-",
                    isset($postbackData->status) ? $postbackData->status : "-"
                ));

                $this->logger->info('Saved to order');
                $order->save();
            } else {
                $this->logger->info('invalid postback (digest mismatch)');
            }
        } catch (\Exception $ex) {
            $this->logger->error($ex->getMessage());
        } finally {
            $this->logger->debug('CityPay:Paylink:processPaylinkPostback End');
        }
    }

    private function determinePostbackAction(
        bool $authorised,
        string $orderState,
        string $orderStatus,
        string $registeredTransaction,
        string $transactionNumber
    ): string {
        if ($authorised) {
            if ($registeredTransaction === $transactionNumber) {
                return 'duplicate';
            }

            if ($registeredTransaction !== '') {
                return 'conflict';
            }

            // Orders paid before the transaction marker was introduced must
            // also treat a retried success as a no-op.
            if ($orderState === Order::STATE_PROCESSING || $orderStatus === Order::STATE_PROCESSING) {
                return 'duplicate';
            }

            return 'authorise';
        }

        // A previous token request may have left a pending status on a processing or terminal order.
        // Only the order state can establish eligibility for cancellation.
        if ($registeredTransaction !== '') {
            return 'ignore_decline';
        }

        if (in_array(
            $orderState,
            [Order::STATE_NEW, Order::STATE_PENDING_PAYMENT],
            true
        )) {
            return 'cancel';
        }

        return 'ignore_decline';
    }

    private function trimString(&$item, $key)
    {
        $item = trim($item);
    }

    private function buildPaylinkRequest(OrderInterface $order)
    {
        $billingAddress = $order->getBillingAddress();

        $postbackHost = $this->scopeConfig->getValue('payment/citypay_gateway/postbackhost');
        $merchantid = $this->scopeConfig->getValue('payment/citypay_gateway/merchantid', \Magento\Store\Model\ScopeInterface::SCOPE_STORE);
        $licencekey = $this->scopeConfig->getValue('payment/citypay_gateway/licencekey', \Magento\Store\Model\ScopeInterface::SCOPE_STORE);
        $orderconfirmationemail = $this->scopeConfig->getValue('payment/citypay_gateway/orderconfirmationemail', \Magento\Store\Model\ScopeInterface::SCOPE_STORE);
        $options = $this->scopeConfig->getValue('payment/citypay_gateway/options', \Magento\Store\Model\ScopeInterface::SCOPE_STORE);

        if ($options != null) {
            $optionsarray = explode(",", $options);
            array_walk($optionsarray, [$this, 'trimString']);
        } else {
            $optionsarray = null;
        }

        $postback_policy = $this->scopeConfig->getValue('payment/citypay_gateway/postback_policy', \Magento\Store\Model\ScopeInterface::SCOPE_STORE);
        $testmode = $this->scopeConfig->getValue('payment/citypay_gateway/testmode', \Magento\Store\Model\ScopeInterface::SCOPE_STORE);

        #get storecode for postback url
        $storeId = $order->getStoreId();
        $storeCode = $this->_storeManager->getStore($storeId)->getCode();

        $configData = [
            'postback' => $postbackHost . '/rest/' . $storeCode . '/V1/paylink/processAuthResponse',
            'redirect_success' => "GET:".$this->urlBuilder->getUrl('checkout/onepage/success'),
            'redirect_failure' => "GET:".$this->urlBuilder->getUrl('checkout/onepage/failure')
        ];
        $streets = $billingAddress->getStreet();#returns an array
        $cardholder = [
            'email' => $order->getCustomerEmail(),
            'firstName' => $billingAddress->getFirstname(),
            'lastName' => $billingAddress->getLastname(),
            'address' => [
                'address1' => count($streets) > 0 ? $streets[0] : null,
                'address2' => count($streets) > 1 ? $streets[1] : null,
                'area' => $billingAddress->getCity() . ($billingAddress->getRegion() != null ? ',' . $billingAddress->getRegion() : ''),
                'postcode' => $billingAddress->getPostcode(),
                'country' => $billingAddress->getCountryId()
            ]
        ];

        if ($postback_policy != null) {
            $configData['postback_policy'] = $postback_policy;
        }

        if ($optionsarray != null) {
            $configData['options'] = $optionsarray;
        }

        $requestData = [
            'test' => $testmode,
            'identifier' => $order->getIncrementId(),
            'amount' => (int)number_format((float)$order->getGrandTotal(), 2, '', ''),
            'merchantId' => (int)$merchantid,
            'licenceKey' => $licencekey,
            'clientVersion' => $this->version . ' Magento-' . $this->productMetadata->getEdition() . ':' . $this->productMetadata->getVersion()
        ];
        if ($orderconfirmationemail) {
            $requestData['email'] = $orderconfirmationemail;
        }
        $requestData['config'] = $configData;
        $requestData['cardholder'] = $cardholder;

        return $requestData;

    }

    /**
     * Builds gateway transfer object
     *
     * @param array $request
     * @return TransferInterface
     */
    public function createHttpRequest(array $request)
    {
        return $this->transferBuilder
            ->setBody($request)
            ->setMethod('POST')
            ->setHeaders(array('content-type:application/json'))
            ->setUri('https://payments.citypay.com/create')
            ->build();
    }

    /**
     * Places request to gateway. Returns result as ENV array
     *
     * @param TransferInterface $transferObject
     * @return string
     */
    public function processHttp(TransferInterface $transferObject)
    {
        $ch = curl_init($transferObject->getUri());
        curl_setopt($ch, CURLOPT_POST, $transferObject->getMethod() == 'POST');
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($transferObject->getBody()));
        curl_setopt($ch, CURLOPT_HTTPHEADER, $transferObject->getHeaders());
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        $response = curl_exec($ch);
        curl_close($ch);
        return $response;
    }

    /**
     * Get logger instance
     *
     * @return \Psr\Log\LoggerInterface
     * @deprecated 100.1.8
     */
    private function getLogger()
    {
        if (!$this->logger) {
            $this->logger = \Magento\Framework\App\ObjectManager::getInstance()->get(\Psr\Log\LoggerInterface::class);
        }
        return $this->logger;
    }

    /**
     * Get Cart repository
     *
     * @return \Magento\Quote\Api\CartRepositoryInterface
     * @deprecated 100.2.0
     */
    private function getCartRepository()
    {
        if (!$this->cartRepository) {
            $this->cartRepository = \Magento\Framework\App\ObjectManager::getInstance()
                ->get(\Magento\Quote\Api\CartRepositoryInterface::class);
        }
        return $this->cartRepository;
    }
}
