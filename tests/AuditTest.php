<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\AuditBundle\Tests;

use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Vivace\AuditBundle\Entity\AuditEntry;
use Vivace\AuditBundle\Service\AuditService;

class AuditTest extends TestCase
{
    public function testAuditEntryHoldsItsData(): void
    {
        $entry = new AuditEntry(['user' => 'user1'], 'object1', 'read', ['var1' => 'one', 'var2' => 'two']);

        self::assertSame(['user' => 'user1'], $entry->getSubject());
        self::assertSame('object1', $entry->getObject());
        self::assertSame('read', $entry->getAction());
        self::assertSame(['var1' => 'one', 'var2' => 'two'], $entry->getContext());
    }

    public function testFormatKeepsJsonSerializableObjectsInsteadOfDroppingThem(): void
    {
        $value = new class implements \JsonSerializable {
            public function jsonSerialize(): array
            {
                return ['kept' => true];
            }
        };

        self::assertSame(['kept' => true], $this->service()->format($value));
    }

    public function testFormatDoesNotFatalOnObjectsWithoutToString(): void
    {
        $value = new class {};

        self::assertSame($value::class, $this->service()->format($value));
    }

    public function testFormatNormalisesDatesAndNestedCollections(): void
    {
        $service = $this->service();

        self::assertSame('2026-07-09T00:00:00.000+00:00', $service->format(new \DateTimeImmutable('2026-07-09', new \DateTimeZone('UTC'))));
        self::assertSame(['a', 'b'], $service->format(new \ArrayIterator(['a', 'b'])));
    }

    public function testFormatKeepsTheValueOfAnEnum(): void
    {
        self::assertSame('shipped', $this->service()->format(AuditTestStatus::Shipped));
        self::assertSame('Pending', $this->service()->format(AuditTestUnitEnum::Pending));
    }

    public function testFormatWritesADateIntervalLikeDoctrine(): void
    {
        self::assertSame('+P00Y00M01DT02H00M00S', $this->service()->format(new \DateInterval('P1DT2H')));
    }

    public function testFormatPassesScalarsAndNullThrough(): void
    {
        $service = $this->service();

        self::assertSame('x', $service->format('x'));
        self::assertSame(42, $service->format(42));
        self::assertTrue($service->format(true));
        self::assertNull($service->format(null));
    }

    public function testFormatRecursesIntoNestedArrays(): void
    {
        $result = $this->service()->format([
            'scalar' => 1,
            'nested' => ['when' => new \DateTimeImmutable('2026-01-02', new \DateTimeZone('UTC'))],
        ]);

        self::assertSame(1, $result['scalar']);
        self::assertSame('2026-01-02T00:00:00.000+00:00', $result['nested']['when']);
    }

    public function testFormatUsesStringableForObjects(): void
    {
        $value = new class implements \Stringable {
            public function __toString(): string
            {
                return 'stringed';
            }
        };

        self::assertSame('stringed', $this->service()->format($value));
    }

    private function service(): AuditService
    {
        return new AuditService($this->createStub(EntityManagerInterface::class));
    }
}

enum AuditTestStatus: string
{
    case Shipped = 'shipped';
}

enum AuditTestUnitEnum
{
    case Pending;
}
