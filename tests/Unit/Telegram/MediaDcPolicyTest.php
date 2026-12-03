<?php

namespace Tests\Unit\Telegram;

use App\Domains\Telegram\Runtime\MediaDcPinConflict;
use App\Domains\Telegram\Runtime\MediaDcPolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class MediaDcPolicyTest extends TestCase
{
    public function test_default_auto_and_explicit_auto_ignore_preference(): void
    {
        $this->assertSame(-4, MediaDcPolicy::resolve(null, 'DC 2')->initial(-4));
        $this->assertSame(-4, MediaDcPolicy::resolve('auto', 'DC 2', 'DC 2')->initial(-4));
        $this->assertSame(-2, MediaDcPolicy::resolve('auto', null)->check(-2, -4));
    }

    public function test_preferred_allows_checkpointed_redirect_but_strict_rejects_it(): void
    {
        $preferred = MediaDcPolicy::resolve('preferred', 'DC 2');
        $this->assertSame(-2, $preferred->initial(-4));
        $this->assertSame(-4, $preferred->check(-4, -2));
        $this->assertNull($preferred->strictPin());
        $strict = MediaDcPolicy::resolve('strict', 2);
        $this->assertSame(2, $strict->strictPin());
        $this->assertSame(-2, $strict->check(-2, -2));
        $this->expectException(MediaDcPinConflict::class);
        $strict->check(-4, -2);
    }

    public function test_legacy_pin_stays_strict(): void
    {
        $policy = MediaDcPolicy::resolve(null, null, 'DC 2');
        $this->assertSame('strict', $policy->mode);
        $this->expectException(MediaDcPinConflict::class);
        $policy->check(-4, -2);
    }

    #[DataProvider('invalidConfigurations')]
    public function test_invalid_configurations_fail_closed(mixed $mode, mixed $target): void
    {
        $this->expectException(RuntimeException::class);
        MediaDcPolicy::resolve($mode, $target);
    }

    public static function invalidConfigurations(): array
    {
        return [['unknown', 2], ['preferred', null], ['strict', 'DC 9'], ['preferred', ''], [true, 2]];
    }
}
