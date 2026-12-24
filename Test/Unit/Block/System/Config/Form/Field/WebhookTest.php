<?php

namespace Pstk\Paystack\Test\Unit\Block\System\Config\Form\Field;

use Magento\Framework\App\RequestInterface;
use Magento\Framework\Data\Form\Element\AbstractElement;
use Magento\Framework\Escaper;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Store\Model\Website;
use PHPUnit\Framework\TestCase;
use Pstk\Paystack\Block\System\Config\Form\Field\Webhook;

class WebhookTest extends TestCase
{
    private const PLACEHOLDER = '{{store_base_url}}paystack/payment/webhook';

    /** @var string The field's HTML from the last render */
    private $html = '';

    private function store(string $baseUrl): Store
    {
        $store = $this->createMock(Store::class);
        $store->method('getBaseUrl')->willReturn($baseUrl);

        return $store;
    }

    /**
     * Renders the field and checks that the element holds the same URL as the text.
     */
    private function shownUrl(?string $websiteParam, StoreManagerInterface $storeManager): string
    {
        $request = $this->createMock(RequestInterface::class);
        $request->method('getParam')->willReturnCallback(function ($name) use ($websiteParam) {
            return $name === 'website' ? $websiteParam : null;
        });

        // The parent constructors need the object manager; the field uses only what is set here.
        $block = (new \ReflectionClass(Webhook::class))->newInstanceWithoutConstructor();
        $properties = ['_request' => $request, '_storeManager' => $storeManager, '_escaper' => new Escaper()];
        foreach ($properties as $property => $value) {
            (new \ReflectionProperty(Webhook::class, $property))->setValue($block, $value);
        }

        $element = new class extends AbstractElement {
            public function __construct()
            {
            }
        };
        $this->html = (new \ReflectionMethod(Webhook::class, '_getElementHtml'))->invoke($block, $element);
        $set = (string) $element->getData('value');

        $printed = htmlspecialchars($set, ENT_QUOTES | ENT_SUBSTITUTE);
        $this->assertStringContainsString("<strong style='color:red;'>$printed</strong>", $this->html);

        return $set;
    }

    public function testMarkupInTheBaseUrlIsPrintedAsText(): void
    {
        $storeManager = $this->createMock(StoreManagerInterface::class);
        $storeManager->method('getStore')
            ->willReturn($this->store('https://shop.example/"><script>alert(1)</script>/'));

        $this->shownUrl(null, $storeManager);

        $this->assertStringNotContainsString('<script', $this->html);
        $this->assertStringContainsString('&quot;&gt;&lt;script&gt;alert(1)&lt;/script&gt;', $this->html);
    }

    private function storeManager(?Website $website = null): StoreManagerInterface
    {
        $storeManager = $this->createMock(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturn($this->store('https://default.example/'));
        if ($website !== null) {
            $storeManager->method('getWebsite')->with('2')->willReturn($website);
        }

        return $storeManager;
    }

    public static function noWebsiteProvider(): array
    {
        return ['absent' => [null], 'empty' => ['']];
    }

    /**
     * @dataProvider noWebsiteProvider
     */
    public function testTheDefaultScopeShowsTheCurrentStoresUrl(?string $websiteParam): void
    {
        $storeManager = $this->storeManager();
        $storeManager->expects($this->never())->method('getWebsite');

        $this->assertSame(
            'https://default.example/paystack/payment/webhook',
            $this->shownUrl($websiteParam, $storeManager)
        );
    }

    public function testAWebsiteShowsTheUrlOfItsDefaultStore(): void
    {
        $website = $this->createMock(Website::class);
        $website->method('getDefaultStore')->willReturn($this->store('https://shop.example/'));

        $this->assertSame(
            'https://shop.example/paystack/payment/webhook',
            $this->shownUrl('2', $this->storeManager($website))
        );
    }

    public function testAnUnknownWebsiteShowsThePlaceholder(): void
    {
        $storeManager = $this->storeManager();
        $storeManager->method('getWebsite')->willThrowException(new NoSuchEntityException());

        $this->assertSame(self::PLACEHOLDER, $this->shownUrl('99', $storeManager));
    }

    public function testAWebsiteWithoutADefaultStoreShowsThePlaceholder(): void
    {
        $website = $this->createMock(Website::class);
        $website->method('getDefaultStore')->willReturn(null);

        $this->assertSame(self::PLACEHOLDER, $this->shownUrl('2', $this->storeManager($website)));
    }

    public function testAFailureReadingTheUrlShowsThePlaceholder(): void
    {
        $store = $this->createMock(Store::class);
        $store->method('getBaseUrl')->willThrowException(new \RuntimeException('no base url'));
        $storeManager = $this->createMock(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturn($store);

        $this->assertSame(self::PLACEHOLDER, $this->shownUrl(null, $storeManager));
    }
}
