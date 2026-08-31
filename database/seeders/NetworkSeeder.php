<?php

namespace Database\Seeders;

use App\Models\AssetNetwork;
use App\Models\Currency;
use App\Models\Network;
use Illuminate\Database\Seeder;

/**
 * Seeds the initial supported blockchain networks and the
 * asset-network combinations required for Phase 1 (USDT ↔ USDC).
 *
 * Per 03_exchange_flows.md and 20_config_matrix.md:
 *   - Only explicitly configured networks are supported.
 *   - Contract addresses / fee values must be reviewed before production.
 *   - Never hard-code network-specific configuration in application logic.
 */
class NetworkSeeder extends Seeder
{
    public function run(): void
    {
        // ── 1. Networks ──────────────────────────────────────────────────────

        $networks = [
            [
                'name'                   => 'TRON (TRC-20)',
                'identifier'             => 'TRC20',
                'chain_id'               => null,
                'required_confirmations' => 20,   // ~1 min on TRON
                'deposit_enabled'        => true,
                'withdrawal_enabled'     => true,
                'active'                 => true,
            ],
            [
                'name'                   => 'Ethereum (ERC-20)',
                'identifier'             => 'ERC20',
                'chain_id'               => '1',
                'required_confirmations' => 12,   // ~2-3 min at 12 blocks
                'deposit_enabled'        => true,
                'withdrawal_enabled'     => true,
                'active'                 => true,
            ],
            [
                'name'                   => 'BNB Smart Chain (BEP-20)',
                'identifier'             => 'BEP20',
                'chain_id'               => '56',
                'required_confirmations' => 15,
                'deposit_enabled'        => true,
                'withdrawal_enabled'     => true,
                'active'                 => false, // disabled until Phase 2
            ],
            [
                'name'                   => 'Solana',
                'identifier'             => 'SOL',
                'chain_id'               => null,
                'required_confirmations' => 32,
                'deposit_enabled'        => false,
                'withdrawal_enabled'     => false,
                'active'                 => false, // Phase 2+
            ],
        ];

        foreach ($networks as $data) {
            Network::updateOrCreate(['identifier' => $data['identifier']], $data);
        }

        // ── 2. Ensure Phase-1 stablecoin currencies exist ────────────────────
        // These may already exist from the existing seeder with different codes.
        // We upsert canonical USDT and USDC records that represent the abstract
        // asset (network-agnostic). Network-specific config lives in asset_networks.

        $usdt = Currency::firstOrCreate(
            ['code' => 'USDT'],
            [
                'name'                     => 'Tether USD',
                'symbol'                   => '₮',
                'type'                     => 'stablecoin',
                'rate_to_base'             => '1.00000000',
                'conversion_rate'          => '1.00000000',
                'percent_decrease_for_buy' => 0.00,
                'percent_increase_for_sell'=> 0.00,
                'reserve'                  => '0.00000000',
                'min_reserve'              => '0.00000000',
                'min_buy'                  => '10.00000000',
                'max_buy'                  => '5000.00000000',
                'min_sell'                 => '10.00000000',
                'max_sell'                 => '5000.00000000',
                'buy_fixed_charge'         => '0.00000000',
                'buy_percent_charge'       => 0.00,
                'sell_fixed_charge'        => '0.00000000',
                'sell_percent_charge'      => 0.00,
                'available_for_buy'        => true,
                'available_for_sell'       => true,
                'auto_rate_update'         => false, // stablecoin — rate is always ~1 USD
                'decimal_places'           => 6,
                'status'                   => 'active',
            ]
        );

        $usdc = Currency::firstOrCreate(
            ['code' => 'USDC'],
            [
                'name'                     => 'USD Coin',
                'symbol'                   => '$',
                'type'                     => 'stablecoin',
                'rate_to_base'             => '1.00000000',
                'conversion_rate'          => '1.00000000',
                'percent_decrease_for_buy' => 0.00,
                'percent_increase_for_sell'=> 0.00,
                'reserve'                  => '0.00000000',
                'min_reserve'              => '0.00000000',
                'min_buy'                  => '10.00000000',
                'max_buy'                  => '5000.00000000',
                'min_sell'                 => '10.00000000',
                'max_sell'                 => '5000.00000000',
                'buy_fixed_charge'         => '0.00000000',
                'buy_percent_charge'       => 0.00,
                'sell_fixed_charge'        => '0.00000000',
                'sell_percent_charge'      => 0.00,
                'available_for_buy'        => true,
                'available_for_sell'       => true,
                'auto_rate_update'         => false,
                'decimal_places'           => 6,
                'status'                   => 'active',
            ]
        );

        // ── 3. Asset-network combinations ────────────────────────────────────
        // Phase 1: USDT and USDC on TRC-20 and ERC-20.
        // All amounts/fees are placeholders — review before production.

        $trc20 = Network::where('identifier', 'TRC20')->firstOrFail();
        $erc20 = Network::where('identifier', 'ERC20')->firstOrFail();

        $assetNetworks = [
            // USDT-TRC20
            [
                'currency_id'        => $usdt->id,
                'network_id'         => $trc20->id,
                'contract_address'   => 'TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t', // mainnet — verify
                'decimals'           => 6,
                'min_deposit'        => '10.000000',
                'max_deposit'        => '5000.000000',
                'min_withdrawal'     => '10.000000',
                'max_withdrawal'     => '5000.000000',
                'withdrawal_fee'     => '1.000000',  // placeholder
                'deposit_enabled'    => true,
                'withdrawal_enabled' => true,
            ],
            // USDT-ERC20
            [
                'currency_id'        => $usdt->id,
                'network_id'         => $erc20->id,
                'contract_address'   => '0xdAC17F958D2ee523a2206206994597C13D831ec7', // mainnet — verify
                'decimals'           => 6,
                'min_deposit'        => '20.000000', // higher min due to gas fees
                'max_deposit'        => '5000.000000',
                'min_withdrawal'     => '20.000000',
                'max_withdrawal'     => '5000.000000',
                'withdrawal_fee'     => '5.000000',  // placeholder (gas)
                'deposit_enabled'    => true,
                'withdrawal_enabled' => true,
            ],
            // USDC-TRC20
            [
                'currency_id'        => $usdc->id,
                'network_id'         => $trc20->id,
                'contract_address'   => 'TEkxiTehnzSmSe2XqrBj4w32RUN966rdz8', // mainnet — verify
                'decimals'           => 6,
                'min_deposit'        => '10.000000',
                'max_deposit'        => '5000.000000',
                'min_withdrawal'     => '10.000000',
                'max_withdrawal'     => '5000.000000',
                'withdrawal_fee'     => '1.000000',
                'deposit_enabled'    => true,
                'withdrawal_enabled' => true,
            ],
            // USDC-ERC20
            [
                'currency_id'        => $usdc->id,
                'network_id'         => $erc20->id,
                'contract_address'   => '0xA0b86991c6218b36c1d19D4a2e9Eb0cE3606eB48', // mainnet — verify
                'decimals'           => 6,
                'min_deposit'        => '20.000000',
                'max_deposit'        => '5000.000000',
                'min_withdrawal'     => '20.000000',
                'max_withdrawal'     => '5000.000000',
                'withdrawal_fee'     => '5.000000',
                'deposit_enabled'    => true,
                'withdrawal_enabled' => true,
            ],
        ];

        foreach ($assetNetworks as $data) {
            AssetNetwork::updateOrCreate(
                [
                    'currency_id' => $data['currency_id'],
                    'network_id'  => $data['network_id'],
                ],
                $data
            );
        }
    }
}
