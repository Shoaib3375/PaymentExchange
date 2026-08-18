<?php

namespace Database\Seeders;

use App\Models\Currency;
use App\Models\Setting;
use App\Models\User;
use App\Models\SubscriptionPaymentMethod;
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
        
        // Add USD to BDT conversion rate
        Setting::setValue('usd_to_bdt_rate', ['value' => 121.4]);

        // 2b. Subscription Payment Methods
        $paymentMethods = [
            [
                'method_type' => 'bkash',
                'method_name' => 'bKash',
                'account_number' => '01890 000 214',
                'account_label' => '(Merchant)',
                'is_active' => true,
            ],
            [
                'method_type' => 'nagad',
                'method_name' => 'Nagad',
                'account_number' => '01712 345 678',
                'account_label' => '(Merchant)',
                'is_active' => true,
            ],
            [
                'method_type' => 'bank',
                'method_name' => 'First Ledger Bank',
                'account_number' => '0021 4487 902',
                'account_label' => null,
                'is_active' => true,
            ],
        ];

        foreach ($paymentMethods as $method) {
            SubscriptionPaymentMethod::firstOrCreate(
                ['method_type' => $method['method_type']],
                $method
            );
        }

        // 3. Currencies Seeding (Fiat & Crypto)
        $currenciesData = [
            [
                'code' => 'USD',
                'name' => 'US Dollar',
                'symbol' => '$',
                'type' => 'fiat',
                'rate_to_base' => 1.00000000,
                'conversion_rate' => 1.00000000,  // 1 USD = 1 USD (base currency)
                'percent_decrease_for_buy' => 2.80,
                'percent_increase_for_sell' => 2.40,
                'buy_at' => 0.972,  // 1 × (1 - 2.8%)
                'sell_at' => 1.024, // 1 × (1 + 2.4%)
                'wallet_id' => 'paypal-wallet-id',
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
                'conversion_rate' => 1.09000000,  // 1 EUR = 1.09 USD
                'percent_decrease_for_buy' => 2.80,
                'percent_increase_for_sell' => 2.40,
                'buy_at' => 1.05872,   // 1.09 × (1 - 2.8%)
                'sell_at' => 1.11716,  // 1.09 × (1 + 2.4%)
                'wallet_id' => 'euro-wallet-id',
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
                'conversion_rate' => 112.00000000,  // 1 USD = 112 BDT (from your images)
                'percent_decrease_for_buy' => 2.80,
                'percent_increase_for_sell' => 2.40,
                'buy_at' => 108.864,   // 112 × (1 - 2.8%) ≈ 109.056
                'sell_at' => 114.688,  // 112 × (1 + 2.4%)
                'wallet_id' => 'bdt-wallet-id',
                'reserve' => 1000000.00000000,
                'min_buy' => 500.00000000,
                'max_buy' => 150000.00000000,
                'min_sell' => 500.00000000,
                'max_sell' => 150000.00000000,
                'gateway' => 'Manual',
                'buy_fixed_charge' => 0.00000000,
                'buy_percent_charge' => 1.50,
                'sell_fixed_charge' => 0.00000000,
                'sell_percent_charge' => 1.50,
                'instruction' => 'Requires KYC validate',
                'status' => 'active',
            ],
            [
                'code' => 'BTC',
                'name' => 'Bitcoin',
                'symbol' => '₿',
                'type' => 'crypto',
                'rate_to_base' => 0.00001500,
                'conversion_rate' => 65000.00000000,  // 1 BTC = 65000 USD
                'percent_decrease_for_buy' => 2.80,
                'percent_increase_for_sell' => 2.40,
                'buy_at' => 63220.00000000,  // 65000 × (1 - 2.8%)
                'sell_at' => 66560.00000000,  // 65000 × (1 + 2.4%)
                'wallet_id' => 'btc-wallet-id',
                'reserve' => 1.50000000,
                'min_buy' => 0.00020000,
                'max_buy' => 0.10000000,
                'min_sell' => 0.00020000,
                'max_sell' => 0.10000000,
                'gateway' => 'Manual',
                'buy_percent_charge' => 0.50,
                'buy_fixed_charge' => 0.00000000,
                'sell_percent_charge' => 0.50,
                'sell_fixed_charge' => 0.00000000,
                'status' => 'active',
            ],
            [
                'code' => 'ETH',
                'name' => 'Ethereum',
                'symbol' => 'Ξ',
                'type' => 'crypto',
                'rate_to_base' => 0.00030000,
                'conversion_rate' => 3500.00000000,  // 1 ETH = 3500 USD
                'percent_decrease_for_buy' => 2.80,
                'percent_increase_for_sell' => 2.40,
                'buy_at' => 3402.00000000,  // 3500 × (1 - 2.8%)
                'sell_at' => 3584.00000000,  // 3500 × (1 + 2.4%)
                'wallet_id' => 'eth-wallet-id',
                'reserve' => 20.00000000,
                'min_buy' => 0.00500000,
                'max_buy' => 2.00000000,
                'min_sell' => 0.00500000,
                'max_sell' => 2.00000000,
                'gateway' => 'Manual',
                'buy_percent_charge' => 0.80,
                'buy_fixed_charge' => 0.00000000,
                'sell_percent_charge' => 0.80,
                'sell_fixed_charge' => 0.00000000,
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
