<?php

namespace Database\Seeders;

use App\Models\SubscriptionService;
use Illuminate\Database\Seeder;

class SubscriptionCatalogSeeder extends Seeder
{
    public function run(): void
    {
        $catalog = [
            // ── AI Tools ──────────────────────────────────────────────────────
            [
                'name' => 'ChatGPT Plus', 'provider' => 'OpenAI', 'category' => 'ai',
                'badge' => 'GPT', 'color' => '#1F7A5C', 'sort_order' => 1,
                'description' => 'Access GPT-4o, advanced reasoning, image generation, and priority speed.',
                'plans' => [
                    ['label' => '1 Month',   'tier' => 'plus', 'duration_months' => 1,  'price_usd' => 20.00,  'is_popular' => true],
                    ['label' => '3 Months',  'tier' => 'plus', 'duration_months' => 3,  'price_usd' => 58.00,  'is_popular' => false],
                    ['label' => '12 Months', 'tier' => 'plus', 'duration_months' => 12, 'price_usd' => 220.00, 'is_popular' => false],
                ],
            ],
            [
                'name' => 'Claude Pro', 'provider' => 'Anthropic', 'category' => 'ai',
                'badge' => 'C', 'color' => '#C9A227', 'sort_order' => 2,
                'description' => 'Priority access to Claude 3.5 Sonnet & Opus with 5× more usage.',
                'plans' => [
                    ['label' => '1 Month',   'tier' => 'pro', 'duration_months' => 1,  'price_usd' => 20.00,  'is_popular' => true],
                    ['label' => '12 Months', 'tier' => 'pro', 'duration_months' => 12, 'price_usd' => 216.00, 'is_popular' => false],
                ],
            ],
            [
                'name' => 'Claude Max', 'provider' => 'Anthropic', 'category' => 'ai',
                'badge' => 'C', 'color' => '#A8871E', 'sort_order' => 3,
                'description' => '20× more usage than Pro — for power users and heavy workloads.',
                'plans' => [
                    ['label' => 'Max 5× — 1 Month',  'tier' => 'max5',  'duration_months' => 1, 'price_usd' => 100.00, 'is_popular' => false],
                    ['label' => 'Max 20× — 1 Month', 'tier' => 'max20', 'duration_months' => 1, 'price_usd' => 200.00, 'is_popular' => false],
                ],
            ],
            [
                'name' => 'Midjourney', 'provider' => 'Midjourney Inc.', 'category' => 'ai',
                'badge' => 'MJ', 'color' => '#12212B', 'sort_order' => 4,
                'description' => 'AI image generation with industry-leading quality and style control.',
                'plans' => [
                    ['label' => 'Basic — 1 Month',    'tier' => 'basic',    'duration_months' => 1, 'price_usd' => 10.00, 'is_popular' => false],
                    ['label' => 'Standard — 1 Month', 'tier' => 'standard', 'duration_months' => 1, 'price_usd' => 30.00, 'is_popular' => true],
                    ['label' => 'Pro — 1 Month',      'tier' => 'pro',      'duration_months' => 1, 'price_usd' => 60.00, 'is_popular' => false],
                    ['label' => 'Mega — 1 Month',     'tier' => 'mega',     'duration_months' => 1, 'price_usd' => 120.00, 'is_popular' => false],
                ],
            ],
            [
                'name' => 'GitHub Copilot', 'provider' => 'GitHub', 'category' => 'ai',
                'badge' => 'GH', 'color' => '#1B323F', 'sort_order' => 5,
                'description' => 'AI pair programmer — code completions, chat, and PR summaries.',
                'plans' => [
                    ['label' => 'Individual — 1 Month',   'tier' => 'individual', 'duration_months' => 1,  'price_usd' => 10.00,  'is_popular' => true],
                    ['label' => 'Individual — 12 Months', 'tier' => 'individual', 'duration_months' => 12, 'price_usd' => 100.00, 'is_popular' => false],
                ],
            ],
            [
                'name' => 'Perplexity Pro', 'provider' => 'Perplexity AI', 'category' => 'ai',
                'badge' => 'PP', 'color' => '#1F7A5C', 'sort_order' => 6,
                'description' => 'Unlimited Pro searches, GPT-4o & Claude access, file uploads.',
                'plans' => [
                    ['label' => '1 Month',   'tier' => 'pro', 'duration_months' => 1,  'price_usd' => 20.00,  'is_popular' => true],
                    ['label' => '12 Months', 'tier' => 'pro', 'duration_months' => 12, 'price_usd' => 200.00, 'is_popular' => false],
                ],
            ],

            // ── Streaming ─────────────────────────────────────────────────────
            [
                'name' => 'Netflix', 'provider' => 'Netflix Inc.', 'category' => 'streaming',
                'badge' => 'N', 'color' => '#B14634', 'sort_order' => 10,
                'description' => 'Unlimited movies, TV shows, and Netflix Originals.',
                'plans' => [
                    ['label' => 'Standard — 1 Month', 'tier' => 'standard', 'duration_months' => 1, 'price_usd' => 15.49, 'is_popular' => true],
                    ['label' => 'Premium — 1 Month',  'tier' => 'premium',  'duration_months' => 1, 'price_usd' => 22.99, 'is_popular' => false],
                ],
            ],
            [
                'name' => 'YouTube Premium', 'provider' => 'Google', 'category' => 'streaming',
                'badge' => 'YT', 'color' => '#B14634', 'sort_order' => 11,
                'description' => 'Ad-free YouTube, background play, and YouTube Music included.',
                'plans' => [
                    ['label' => '1 Month',   'tier' => 'individual', 'duration_months' => 1,  'price_usd' => 13.99, 'is_popular' => true],
                    ['label' => '12 Months', 'tier' => 'individual', 'duration_months' => 12, 'price_usd' => 139.99, 'is_popular' => false],
                ],
            ],
            [
                'name' => 'Amazon Prime', 'provider' => 'Amazon', 'category' => 'streaming',
                'badge' => 'A', 'color' => '#A8871E', 'sort_order' => 12,
                'description' => 'Prime Video, free shipping, Prime Music, and more.',
                'plans' => [
                    ['label' => '1 Month',   'tier' => 'prime', 'duration_months' => 1,  'price_usd' => 14.99,  'is_popular' => false],
                    ['label' => '12 Months', 'tier' => 'prime', 'duration_months' => 12, 'price_usd' => 139.00, 'is_popular' => true],
                ],
            ],

            // ── Music ─────────────────────────────────────────────────────────
            [
                'name' => 'Spotify Premium', 'provider' => 'Spotify', 'category' => 'music',
                'badge' => 'S', 'color' => '#1F7A5C', 'sort_order' => 20,
                'description' => 'Ad-free music, offline listening, and unlimited skips.',
                'plans' => [
                    ['label' => 'Individual — 1 Month',   'tier' => 'individual', 'duration_months' => 1,  'price_usd' => 11.99, 'is_popular' => true],
                    ['label' => 'Individual — 3 Months',  'tier' => 'individual', 'duration_months' => 3,  'price_usd' => 35.97, 'is_popular' => false],
                    ['label' => 'Individual — 12 Months', 'tier' => 'individual', 'duration_months' => 12, 'price_usd' => 143.88, 'is_popular' => false],
                ],
            ],
            [
                'name' => 'Apple Music', 'provider' => 'Apple', 'category' => 'music',
                'badge' => '♪', 'color' => '#5B6B70', 'sort_order' => 21,
                'description' => '100M+ songs, spatial audio, and lossless quality.',
                'plans' => [
                    ['label' => 'Individual — 1 Month',   'tier' => 'individual', 'duration_months' => 1,  'price_usd' => 10.99, 'is_popular' => true],
                    ['label' => 'Individual — 12 Months', 'tier' => 'individual', 'duration_months' => 12, 'price_usd' => 109.99, 'is_popular' => false],
                ],
            ],

            // ── Software ──────────────────────────────────────────────────────
            [
                'name' => 'Microsoft 365', 'provider' => 'Microsoft', 'category' => 'software',
                'badge' => 'M365', 'color' => '#1B323F', 'sort_order' => 30,
                'description' => 'Word, Excel, PowerPoint, Outlook, Teams, and 1TB OneDrive.',
                'plans' => [
                    ['label' => 'Personal — 1 Month',   'tier' => 'personal', 'duration_months' => 1,  'price_usd' => 6.99,  'is_popular' => false],
                    ['label' => 'Personal — 12 Months', 'tier' => 'personal', 'duration_months' => 12, 'price_usd' => 69.99, 'is_popular' => true],
                    ['label' => 'Family — 12 Months',   'tier' => 'family',   'duration_months' => 12, 'price_usd' => 99.99, 'is_popular' => false],
                ],
            ],
            [
                'name' => 'Adobe Creative Cloud', 'provider' => 'Adobe', 'category' => 'software',
                'badge' => 'Cc', 'color' => '#B14634', 'sort_order' => 31,
                'description' => 'All 20+ Creative Cloud apps including Photoshop, Illustrator, Premiere.',
                'plans' => [
                    ['label' => 'All Apps — 1 Month',   'tier' => 'all-apps', 'duration_months' => 1,  'price_usd' => 54.99,  'is_popular' => false],
                    ['label' => 'All Apps — 12 Months', 'tier' => 'all-apps', 'duration_months' => 12, 'price_usd' => 599.88, 'is_popular' => true],
                ],
            ],
            [
                'name' => 'Canva Pro', 'provider' => 'Canva', 'category' => 'software',
                'badge' => 'Ca', 'color' => '#1F7A5C', 'sort_order' => 32,
                'description' => 'Premium templates, Brand Kit, background remover, and Magic AI tools.',
                'plans' => [
                    ['label' => '1 Month',   'tier' => 'pro', 'duration_months' => 1,  'price_usd' => 12.99,  'is_popular' => false],
                    ['label' => '12 Months', 'tier' => 'pro', 'duration_months' => 12, 'price_usd' => 119.99, 'is_popular' => true],
                ],
            ],

            // ── Cloud & Storage ───────────────────────────────────────────────
            [
                'name' => 'Google One', 'provider' => 'Google', 'category' => 'cloud',
                'badge' => 'G1', 'color' => '#C9A227', 'sort_order' => 40,
                'description' => 'Extra Google storage shared across Gmail, Drive, and Photos.',
                'plans' => [
                    ['label' => '100 GB — 1 Month',   'tier' => '100gb', 'duration_months' => 1,  'price_usd' => 1.99,  'is_popular' => false],
                    ['label' => '100 GB — 12 Months', 'tier' => '100gb', 'duration_months' => 12, 'price_usd' => 19.99, 'is_popular' => true],
                    ['label' => '200 GB — 1 Month',   'tier' => '200gb', 'duration_months' => 1,  'price_usd' => 2.99,  'is_popular' => false],
                    ['label' => '2 TB — 1 Month',     'tier' => '2tb',   'duration_months' => 1,  'price_usd' => 9.99,  'is_popular' => false],
                ],
            ],
            [
                'name' => 'iCloud+', 'provider' => 'Apple', 'category' => 'cloud',
                'badge' => '☁', 'color' => '#5B6B70', 'sort_order' => 41,
                'description' => 'iCloud storage with Private Relay, Hide My Email, and HomeKit Secure Video.',
                'plans' => [
                    ['label' => '50 GB — 1 Month',  'tier' => '50gb',  'duration_months' => 1, 'price_usd' => 0.99, 'is_popular' => false],
                    ['label' => '200 GB — 1 Month', 'tier' => '200gb', 'duration_months' => 1, 'price_usd' => 2.99, 'is_popular' => true],
                    ['label' => '2 TB — 1 Month',   'tier' => '2tb',   'duration_months' => 1, 'price_usd' => 9.99, 'is_popular' => false],
                ],
            ],

            // ── Social ────────────────────────────────────────────────────────
            [
                'name' => 'Discord Nitro', 'provider' => 'Discord', 'category' => 'social',
                'badge' => 'D', 'color' => '#5865F2', 'sort_order' => 50,
                'description' => 'Custom emoji, HD video, server boosts, and larger file uploads.',
                'plans' => [
                    ['label' => 'Basic — 1 Month',   'tier' => 'basic', 'duration_months' => 1,  'price_usd' => 2.99,  'is_popular' => false],
                    ['label' => 'Nitro — 1 Month',   'tier' => 'nitro', 'duration_months' => 1,  'price_usd' => 9.99,  'is_popular' => true],
                    ['label' => 'Nitro — 12 Months', 'tier' => 'nitro', 'duration_months' => 12, 'price_usd' => 99.99, 'is_popular' => false],
                ],
            ],
            [
                'name' => 'X Premium', 'provider' => 'X Corp.', 'category' => 'social',
                'badge' => 'X', 'color' => '#12212B', 'sort_order' => 51,
                'description' => 'Blue checkmark, longer posts, reduced ads, and early feature access.',
                'plans' => [
                    ['label' => 'Basic — 1 Month',    'tier' => 'basic',    'duration_months' => 1, 'price_usd' => 3.00,  'is_popular' => false],
                    ['label' => 'Premium — 1 Month',  'tier' => 'premium',  'duration_months' => 1, 'price_usd' => 8.00,  'is_popular' => true],
                    ['label' => 'Premium+ — 1 Month', 'tier' => 'premium+', 'duration_months' => 1, 'price_usd' => 16.00, 'is_popular' => false],
                ],
            ],
        ];

        foreach ($catalog as $item) {
            $plans = $item['plans'];
            unset($item['plans']);

            $service = SubscriptionService::firstOrCreate(
                ['name' => $item['name'], 'provider' => $item['provider']],
                array_merge($item, ['status' => 'active'])
            );

            foreach ($plans as $plan) {
                $service->plans()->firstOrCreate(
                    ['label' => $plan['label']],
                    array_merge($plan, ['status' => 'active'])
                );
            }
        }
    }
}
