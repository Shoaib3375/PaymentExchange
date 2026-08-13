<?php

namespace Database\Seeders;

use App\Models\Currency;
use App\Models\PaymentMethod;
use App\Models\Setting;
use App\Models\User;
use App\Services\SettingService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Role;
use Spatie\Permission\Models\Permission;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        // 1. Roles & Permissions seeding
        $permissions = [
            'manage_users',
            'manage_currencies',
            'manage_exchanges',
            'manage_wallets',
            'manage_settings',
            'manage_kyc',
            'manage_support',
            'manage_roles',
            'manage_logs',
        ];

        foreach ($permissions as $permissionName) {
            Permission::firstOrCreate(['name' => $permissionName, 'guard_name' => 'web']);
        }

        $adminRole = Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $customerRole = Role::firstOrCreate(['name' => 'customer', 'guard_name' => 'web']);

        $adminRole->syncPermissions($permissions);

        // 2. Default System Settings
        foreach (SettingService::defaults() as $key => $value) {
            Setting::setValue($key, ['enabled' => $value]);
        }

        // 3. Currencies Seeding (Fiat & Crypto)
        $currenciesData = [
            [
                'code' => 'USD',
                'name' => 'US Dollar',
                'symbol' => '$',
                'type' => 'fiat',
                'rate_to_base' => 1.00000000,
                'reserve' => 50000.00000000,
                'min_buy' => 10.00000000,
                'max_buy' => 5000.00000000,
                'min_sell' => 10.00000000,
                'max_sell' => 5000.00000000,
                'gateway' => 'Manual',
                'buy_percent_charge' => 1.50,
                'sell_percent_charge' => 1.50,
                'status' => 'active',
            ],
            [
                'code' => 'EUR',
                'name' => 'Euro',
                'symbol' => '€',
                'type' => 'fiat',
                'rate_to_base' => 0.92000000,
                'reserve' => 45000.00000000,
                'min_buy' => 10.00000000,
                'max_buy' => 5000.00000000,
                'min_sell' => 10.00000000,
                'max_sell' => 5000.00000000,
                'gateway' => 'Manual',
                'buy_percent_charge' => 1.50,
                'sell_percent_charge' => 1.50,
                'status' => 'active',
            ],
            [
                'code' => 'BDT',
                'name' => 'Bangladeshi Taka',
                'symbol' => '৳',
                'type' => 'fiat',
                'rate_to_base' => 110.00000000,
                'reserve' => 1000000.00000000,
                'min_buy' => 500.00000000,
                'max_buy' => 150000.00000000,
                'min_sell' => 500.00000000,
                'max_sell' => 150000.00000000,
                'gateway' => 'Manual',
                'buy_fixed_charge' => 20.00000000,
                'sell_fixed_charge' => 20.00000000,
                'instruction' => 'Requires KYC validate',
                'status' => 'active',
            ],
            [
                'code' => 'BTC',
                'name' => 'Bitcoin',
                'symbol' => '₿',
                'type' => 'crypto',
                'rate_to_base' => 0.00001500, // Normalized
                'reserve' => 1.50000000,
                'min_buy' => 0.00020000,
                'max_buy' => 0.10000000,
                'min_sell' => 0.00020000,
                'max_sell' => 0.10000000,
                'gateway' => 'Manual',
                'buy_percent_charge' => 0.50,
                'sell_percent_charge' => 0.50,
                'status' => 'active',
            ],
            [
                'code' => 'ETH',
                'name' => 'Ethereum',
                'symbol' => 'Ξ',
                'type' => 'crypto',
                'rate_to_base' => 0.00030000,
                'reserve' => 20.00000000,
                'min_buy' => 0.00500000,
                'max_buy' => 2.00000000,
                'min_sell' => 0.00500000,
                'max_sell' => 2.00000000,
                'gateway' => 'Manual',
                'buy_percent_charge' => 0.80,
                'sell_percent_charge' => 0.80,
                'status' => 'active',
            ]
        ];

        foreach ($currenciesData as $currency) {
            Currency::firstOrCreate(['code' => $currency['code']], $currency);
        }

        // Update BDT with image if the file exists
        $bdtImagePath = 'currencies/OSYtMc0zVG7SuXmfm4F3KGcpX3OKPJOLe3LiiNae.png';
        if (\Illuminate\Support\Facades\Storage::disk('public')->exists($bdtImagePath)) {
            Currency::where('code', 'BDT')->update(['image_path' => $bdtImagePath]);
        }

        // 3.5 Payment Methods Seeding
        $paymentMethodsData = [
            [
                'name' => 'Bank Transfer',
                'type' => 'bank',
                'currency_id' => null,
                'account_details' => [
                    'bank_name' => 'ABC Bank',
                    'account_number' => '1234567890',
                    'swift_code' => 'ABCDUS33',
                ],
                'instructions' => 'Transfer to the account details above. Use your reference as transaction ID.',
                'status' => 'active',
            ],
            [
                'name' => 'bKash',
                'type' => 'mobile_wallet',
                'currency_id' => Currency::where('code', 'BDT')->first()?->id,
                'account_details' => [
                    'merchant_number' => '01700000000',
                ],
                'instructions' => 'Send money to the merchant number. Reference will be shared after approval.',
                'status' => 'active',
            ],
            [
                'name' => 'Nagad',
                'type' => 'mobile_wallet',
                'currency_id' => Currency::where('code', 'BDT')->first()?->id,
                'account_details' => [
                    'merchant_number' => '01800000000',
                ],
                'instructions' => 'Send money to the merchant number. Reference will be shared after approval.',
                'status' => 'active',
            ],
            [
                'name' => 'Credit Card',
                'type' => 'card_gateway',
                'currency_id' => Currency::where('code', 'USD')->first()?->id,
                'account_details' => [
                    'processor' => 'Stripe',
                    'public_key' => 'pk_live_demo',
                ],
                'instructions' => 'Card details will be collected securely.',
                'status' => 'active',
            ],
        ];

        foreach ($paymentMethodsData as $method) {
            PaymentMethod::firstOrCreate(
                ['name' => $method['name']],
                $method
            );
        }

        // 4. Default Users (Admin & Customer)
        $admin = User::firstOrCreate(
            ['email' => 'admin@example.com'],
            [
                'name' => 'Agio Admin',
                'username' => 'admin',
                'password' => Hash::make('password123'),
                'country' => 'Bangladesh',
                'is_admin' => true,
                'status' => 'active',
            ]
        );
        $admin->assignRole($adminRole);

        $customer = User::firstOrCreate(
            ['email' => 'customer@example.com'],
            [
                'name' => 'Agio Customer',
                'username' => 'customer',
                'password' => Hash::make('password123'),
                'country' => 'United States',
                'is_admin' => false,
                'status' => 'active',
            ]
        );
        $customer->assignRole($customerRole);
    }
}
