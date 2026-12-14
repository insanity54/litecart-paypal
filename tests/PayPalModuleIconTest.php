<?php

declare(strict_types=1);

namespace {
    if (!class_exists('language', false)) {
        class language
        {
            public static function translate(string $key, ?string $fallback = null, mixed ...$args): string
            {
                return $fallback ?? $key;
            }
        }
    }

    if (!class_exists('settings', false)) {
        class settings
        {
            public static function get(string $key): string
            {
                return '';
            }
        }
    }

    if (!class_exists('session', false)) {
        class session
        {
            /** @var array<string, mixed> */
            public static array $data = [];
        }
    }

    require_once __DIR__ . '/../public_html/includes/modules/payment/pm_paypal.inc.php';
}

namespace LiteCartPayPal\Tests {

    use PHPUnit\Framework\TestCase;

    final class PayPalModuleIconTest extends TestCase
    {
        private const DEFAULT_ICON = 'images/payment/paypal.png';

        /**
         * @param array<string, mixed> $settings
         */
        private function module(array $settings): \pm_paypal
        {
            $module = new \pm_paypal();
            $module->settings = array_merge([
                'status' => '1',
                'client_id' => 'client_abc',
                'client_secret' => 'secret_xyz',
                'sandbox' => '1',
                'fee' => '0',
                'tax_class_id' => '',
                'order_status_id' => '',
                'icon' => '',
                'debug' => '0',
            ], $settings);

            return $module;
        }

        public function testPaymentOptionUsesBundledOfficialLogoByDefault(): void
        {
            $options = $this->module([])->options([], 0, 0, 'USD', []);

            self::assertIsArray($options);
            self::assertSame(self::DEFAULT_ICON, $options['options'][0]['icon']);
            self::assertFileExists(__DIR__ . '/../public_html/' . self::DEFAULT_ICON);
        }

        public function testCustomIconSettingIsPreserved(): void
        {
            $options = $this->module(['icon' => 'images/payment/custom.png'])->options([], 0, 0, 'USD', []);

            self::assertIsArray($options);
            self::assertSame('images/payment/custom.png', $options['options'][0]['icon']);
        }

        public function testIconSettingDefaultsToBundledOfficialLogo(): void
        {
            $iconSetting = null;
            foreach ($this->module([])->settings() as $setting) {
                if (($setting['key'] ?? null) === 'icon') {
                    $iconSetting = $setting;
                    break;
                }
            }

            self::assertNotNull($iconSetting);
            self::assertSame(self::DEFAULT_ICON, $iconSetting['default_value']);
        }

        public function testCheckoutOptionShowsOfficialLogo(): void
        {
            $options = $this->module([])->options([], 0, 0, 'USD', []);

            self::assertIsArray($options);
            self::assertStringContainsString('<img', $options['options'][0]['description']);
            self::assertStringContainsString(self::DEFAULT_ICON, $options['options'][0]['description']);
        }

        public function testModuleVersionIs101(): void
        {
            self::assertSame('1.0.1', $this->module([])->version);
        }
    }
}
