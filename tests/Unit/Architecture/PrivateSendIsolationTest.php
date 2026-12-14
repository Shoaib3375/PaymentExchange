<?php

declare(strict_types=1);

namespace Tests\Unit\Architecture;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Private Send is isolated from Guest Exchange, the ledger, wallets, holds and the swap provider layer.
 * V1 posts nothing to any ledger and handles money only as decimal strings (no float).
 *
 * Plain PHPUnit: no application boot. Comments and string literals are stripped before matching, so only code counts.
 */
#[Group('private-send')]
class PrivateSendIsolationTest extends TestCase
{
    /** Class names Private Send code must not reference. */
    private const FORBIDDEN_CLASSES = [
        'LedgerService', 'LedgerPostingService', 'WalletLedgerService', 'HoldService',
        'Order', 'Quote', 'GuestExchange', 'ProviderAdapterFactory', 'LiquidityRouter', 'LiquidityProvider',
        'LiquidityProviderInterface', 'ProviderApiLogger', 'ProviderHttpClient', 'ProviderAdapterInterface',
        'ScreeningGate', 'OrderService', 'QuoteService', 'GuestLimitService', 'OrderManualReviewService',
    ];

    /** Forbidden namespaces (prefix match on `use` and fully qualified names). */
    private const FORBIDDEN_NAMESPACE_PREFIXES = [
        'App\\Exchange\\', 'App\\Domain\\GuestReview\\', 'App\\Services\\Fintech\\',
    ];

    private const FLOAT_PATTERNS = [
        '/\(\s*(float|double)\s*\)/', '/\bfloatval\s*\(/', '/\bdoubleval\s*\(/', '/\bfloat\b/',
        '/\bround\s*\(/', '/\bfloor\s*\(/', '/\bceil\s*\(/', '/\bnumber_format\s*\(/', '/\b\d+\.\d+\b/',
    ];

    public function test_private_send_code_does_not_reference_forbidden_classes_or_namespaces(): void
    {
        $violations = [];
        foreach ($this->privateSendFiles() as $file) {
            $code = $this->codeOnly($file);
            foreach (self::FORBIDDEN_CLASSES as $class) {
                if (preg_match('/(?<![A-Za-z0-9_])'.preg_quote($class, '/').'(?![A-Za-z0-9_])/', $code) === 1) {
                    $violations[] = basename($file).' references '.$class;
                }
            }
            foreach (self::FORBIDDEN_NAMESPACE_PREFIXES as $prefix) {
                if (str_contains($code, $prefix)) {
                    $violations[] = basename($file).' references namespace '.$prefix;
                }
            }
        }

        $this->assertSame([], $violations);
        $this->assertNotEmpty($this->privateSendFiles(), 'scan must find files');
    }

    public function test_domain_code_has_no_float_money_handling(): void
    {
        $violations = [];
        foreach ($this->domainFiles() as $file) {
            $code = $this->codeOnly($file);
            foreach (self::FLOAT_PATTERNS as $pattern) {
                if (preg_match($pattern, $code, $m) === 1) {
                    $violations[] = basename($file).' matches '.$pattern.' ('.$m[0].')';
                }
            }
        }

        $this->assertSame([], $violations);
    }

    public function test_no_other_private_send_class_calls_env(): void
    {
        foreach ($this->privateSendFiles() as $file) {
            $this->assertDoesNotMatchRegularExpression('/\benv\s*\(/', $this->codeOnly($file), basename($file));
        }
    }

    /** @return list<string> */
    private function domainFiles(): array
    {
        return $this->phpFilesUnder($this->root().'/app/Domain/PrivateSend');
    }

    /** @return list<string> */
    private function privateSendFiles(): array
    {
        $root = $this->root();
        $files = $this->domainFiles();
        foreach (['app/Http/Controllers/Api/PrivateSend', 'app/Http/Controllers/Admin/PrivateSend', 'app/Http/Middleware/PrivateSend', 'app/Http/Requests/PrivateSend', 'app/Http/Resources/PrivateSend'] as $dir) {
            $files = array_merge($files, $this->phpFilesUnder($root.'/'.$dir));
        }
        foreach (['app/Providers/PrivateSendServiceProvider.php', 'routes/private_send.php'] as $file) {
            if (is_file($root.'/'.$file)) {
                $files[] = $root.'/'.$file;
            }
        }

        return $files;
    }

    /** @return list<string> */
    private function phpFilesUnder(string $dir): array
    {
        if (! is_dir($dir)) {
            return [];
        }
        $out = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if ($f->isFile() && $f->getExtension() === 'php') {
                $out[] = $f->getPathname();
            }
        }
        sort($out);

        return $out;
    }

    private function codeOnly(string $file): string
    {
        $skip = [T_COMMENT, T_DOC_COMMENT, T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE, T_INLINE_HTML];
        $code = '';
        foreach (token_get_all((string) file_get_contents($file)) as $token) {
            if (is_array($token)) {
                if (! in_array($token[0], $skip, true)) {
                    $code .= $token[1];
                }
            } else {
                $code .= $token;
            }
        }

        return $code;
    }

    private function root(): string
    {
        return dirname(__DIR__, 3);
    }
}
