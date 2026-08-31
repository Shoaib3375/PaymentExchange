<?php

namespace Database\Seeders;

use App\Models\Currency;
use App\Models\Setting;
use App\Models\User;
use App\Models\SubscriptionPaymentMethod;
use App\Services\SettingService;
use Illuminate\Database\Seeder;
use Database\Seeders\JurisdictionSeeder;
use Database\Seeders\LiquidityProviderSeeder;
use Database\Seeders\NetworkSeeder;use Illuminate\Support\Facades\Hash;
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

        // 3. Currencies Seeding - Different payment methods with different rates
        $currenciesData = [
            // BDT - Base currency
            [
                'code' => 'BDT',
                'name' => 'Bangladeshi Taka',
                'symbol' => '৳',
                'type' => 'fiat',
                'rate_to_base' => 1.00000000,
                'conversion_rate' => 1.00000000,
                'percent_decrease_for_buy' => 0.00,
                'percent_increase_for_sell' => 0.00,
                'buy_at' => 1.00000000,
                'sell_at' => 1.00000000,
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
                'instruction' => 'Base currency',
                'status' => 'active',
                'wallet_fields' => [
                    [
                        'name' => 'account_number',
                        'label' => 'Account Number',
                        'type' => 'text',
                        'required' => true,
                        'placeholder' => 'e.g., 1234567890'
                    ],
                    [
                        'name' => 'branch',
                        'label' => 'Branch',
                        'type' => 'text',
                        'required' => true,
                        'placeholder' => 'e.g., Dhaka Main Branch'
                    ]
                ]
            ],
            
            // EUR
            [
                'code' => 'EUR',
                'name' => 'Euro',
                'symbol' => '€',
                'type' => 'fiat',
                'rate_to_base' => 130.00000000, // 1 EUR = 130 BDT
                'conversion_rate' => 130.00000000,
                'percent_decrease_for_buy' => 1.00,
                'percent_increase_for_sell' => 2.90,
                'buy_at' => 128.70000000,
                'sell_at' => 133.77000000,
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
                'wallet_fields' => [
                    [
                        'name' => 'iban',
                        'label' => 'IBAN',
                        'type' => 'text',
                        'required' => true,
                        'placeholder' => 'e.g., DE89370400440532013000'
                    ],
                    [
                        'name' => 'account_holder',
                        'label' => 'Account Holder Name',
                        'type' => 'text',
                        'required' => true,
                        'placeholder' => 'Your full name'
                    ]
                ]
            ],
            
            // Wise USD - Rate: 120 BDT
            [
                'code' => 'USD-WISE',
                'name' => 'Wise USD',
                'symbol' => '$',
                'type' => 'fiat',
                'rate_to_base' => 120.00000000, // 1 USD = 120 BDT
                'conversion_rate' => 120.00000000,
                'percent_decrease_for_buy' => 1.00,
                'percent_increase_for_sell' => 2.50,
                'buy_at' => 118.80000000,
                'sell_at' => 123.00000000,
                'wallet_id' => 'wise-usd-wallet@example.com',
                'reserve' => 50000.00000000,
                'min_buy' => 10.00000000,
                'max_buy' => 5000.00000000,
                'min_sell' => 10.00000000,
                'max_sell' => 5000.00000000,
                'gateway' => 'Wise',
                'buy_percent_charge' => 1.50,
                'sell_percent_charge' => 1.50,
                'status' => 'active',
                'wallet_fields' => [
                    [
                        'name' => 'email',
                        'label' => 'Wise Email Address',
                        'type' => 'email',
                        'required' => true,
                        'placeholder' => 'your@email.com'
                    ]
                ]
            ],
            
            // Volet USD - Rate: 122 BDT
            [
                'code' => 'USD-VOLET',
                'name' => 'Volet USD',
                'symbol' => '$',
                'type' => 'fiat',
                'rate_to_base' => 122.00000000, // 1 USD = 122 BDT
                'conversion_rate' => 122.00000000,
                'percent_decrease_for_buy' => 1.00,
                'percent_increase_for_sell' => 2.50,
                'buy_at' => 120.78000000,
                'sell_at' => 125.05000000,
                'wallet_id' => 'volet-usd-wallet@example.com',
                'reserve' => 50000.00000000,
                'min_buy' => 10.00000000,
                'max_buy' => 5000.00000000,
                'min_sell' => 10.00000000,
                'max_sell' => 5000.00000000,
                'gateway' => 'Volet',
                'buy_percent_charge' => 1.50,
                'sell_percent_charge' => 1.50,
                'status' => 'active',
                'wallet_fields' => [
                    [
                        'name' => 'wallet_address',
                        'label' => 'Volet USD Wallet Address',
                        'type' => 'text',
                        'required' => true,
                        'placeholder' => 'e.g., volet@username'
                    ],
                    [
                        'name' => 'phone',
                        'label' => 'Phone Number',
                        'type' => 'tel',
                        'required' => true,
                        'placeholder' => '+1234567890'
                    ],
                    [
                        'name' => 'email',
                        'label' => 'Email',
                        'type' => 'email',
                        'required' => true,
                        'placeholder' => 'your@email.com'
                    ]
                ]
            ],
            
            // Tether USDT TRC20 - Rate: 125 BDT
            [
                'code' => 'USDT-TRC20',
                'name' => 'Tether USDT (TRC20)',
                'symbol' => '₮',
                'type' => 'stablecoin',
                'rate_to_base' => 125.00000000, // 1 USDT = 125 BDT
                'conversion_rate' => 125.00000000,
                'percent_decrease_for_buy' => 1.00,
                'percent_increase_for_sell' => 2.50,
                'buy_at' => 123.75000000,
                'sell_at' => 128.13000000,
                'wallet_id' => 'TRC20:TYourWalletAddressHere123456',
                'reserve' => 100000.00000000,
                'min_buy' => 10.00000000,
                'max_buy' => 10000.00000000,
                'min_sell' => 10.00000000,
                'max_sell' => 10000.00000000,
                'gateway' => 'Crypto (TRC20)',
                'buy_percent_charge' => 1.00,
                'sell_percent_charge' => 1.00,
                'instruction' => 'TRON network - Low fees, fast confirmation',
                'status' => 'active',
                'wallet_fields' => [
                    [
                        'name' => 'wallet_address',
                        'label' => 'TRON Wallet Address',
                        'type' => 'text',
                        'required' => true,
                        'placeholder' => 'T...'
                    ]
                ]
            ],
            
            // Tether USDT BEP20 - Rate: 126 BDT
            [
                'code' => 'USDT-BEP20',
                'name' => 'Tether USDT (BEP20)',
                'symbol' => '₮',
                'type' => 'stablecoin',
                'rate_to_base' => 126.00000000, // 1 USDT = 126 BDT
                'conversion_rate' => 126.00000000,
                'percent_decrease_for_buy' => 1.00,
                'percent_increase_for_sell' => 2.50,
                'buy_at' => 124.74000000,
                'sell_at' => 129.15000000,
                'wallet_id' => 'BEP20:0xYourBinanceSmartChainWallet',
                'reserve' => 100000.00000000,
                'min_buy' => 10.00000000,
                'max_buy' => 10000.00000000,
                'min_sell' => 10.00000000,
                'max_sell' => 10000.00000000,
                'gateway' => 'Crypto (BEP20)',
                'buy_percent_charge' => 1.00,
                'sell_percent_charge' => 1.00,
                'instruction' => 'Binance Smart Chain - Low fees, fast confirmation',
                'status' => 'active',
                'wallet_fields' => [
                    [
                        'name' => 'wallet_address',
                        'label' => 'BSC Wallet Address',
                        'type' => 'text',
                        'required' => true,
                        'placeholder' => '0x...'
                    ]
                ]
            ],
        ];

        foreach ($currenciesData as $currency) {
            Currency::updateOrCreate(['code' => $currency['code']], $currency);
        }

        // Update BDT with image if the file exists
        $bdtImagePath = 'currencies/OSYtMc0zVG7SuXmfm4F3KGcpX3OKPJOLe3LiiNae.png';
        if (\Illuminate\Support\Facades\Storage::disk('public')->exists($bdtImagePath)) {
            Currency::where('code', 'BDT')->update(['image_path' => $bdtImagePath]);
        }

        // 4. Networks and asset-network combinations (Phase 1: USDT/USDC on TRC-20/ERC-20)
        $this->call(NetworkSeeder::class);

        // 5. Sandbox liquidity provider (development only)
        $this->call(LiquidityProviderSeeder::class);

        // 6. Default jurisdiction rules (placeholder — review before production)
        $this->call(JurisdictionSeeder::class);

        // 7. Default Users (Admin & Customer)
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
