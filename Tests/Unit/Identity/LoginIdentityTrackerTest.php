<?php

declare(strict_types=1);

/*
 * This file is part of the package mfc/oauth2.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

namespace Mfc\OAuth2\Tests\Unit\Identity;

use Mfc\OAuth2\Identity\LoginIdentityTracker;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

final class LoginIdentityTrackerTest extends UnitTestCase
{
    #[Test]
    public function identityIsHandedOverToTheUserItBelongsTo(): void
    {
        $tracker = new LoginIdentityTracker();
        $tracker->remember(5, 42);

        self::assertNull($tracker->consume(6));
    }

    #[Test]
    public function identityCanOnlyBeTakenOnce(): void
    {
        $tracker = new LoginIdentityTracker();
        $tracker->remember(5, 42);

        self::assertSame(42, $tracker->consume(5));
        self::assertNull($tracker->consume(5));
    }

    #[Test]
    public function takingForAnotherUserDiscardsTheValue(): void
    {
        $tracker = new LoginIdentityTracker();
        $tracker->remember(5, 42);

        $tracker->consume(6);

        self::assertNull($tracker->consume(5));
    }

    #[Test]
    public function laterLoginReplacesEarlierOne(): void
    {
        $tracker = new LoginIdentityTracker();
        $tracker->remember(5, 42);
        $tracker->remember(6, 43);

        self::assertSame(43, $tracker->consume(6));
        self::assertNull($tracker->consume(5));
    }
}
