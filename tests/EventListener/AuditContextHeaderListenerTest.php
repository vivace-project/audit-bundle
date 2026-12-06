<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\AuditBundle\Tests\EventListener;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Vivace\AuditBundle\EventListener\AuditContextHeaderListener;
use Vivace\AuditBundle\Tests\Fixtures\SampleController;

class AuditContextHeaderListenerTest extends TestCase
{
    public function testCapturesOptedInHeaderTrimmedIntoContext(): void
    {
        $request = new Request();
        $request->headers->set('x-audit-context', '  agent-007  ');

        $this->dispatch([new SampleController(), 'withHeader'], $request);

        self::assertSame(['onBehalfOf' => 'agent-007'], $request->attributes->get(AuditContextHeaderListener::REQUEST_ATTRIBUTE));
    }

    public function testHeaderValueIsTruncatedMultibyteSafe(): void
    {
        $request = new Request();
        // 300 two-byte characters: byte-based substr would cut mid-character; mb_substr keeps 255 whole chars.
        $request->headers->set('x-audit-context', str_repeat('ä', 300));

        $this->dispatch([new SampleController(), 'withHeader'], $request);

        $value = $request->attributes->get(AuditContextHeaderListener::REQUEST_ATTRIBUTE)['onBehalfOf'];
        self::assertSame(AuditContextHeaderListener::MAX_HEADER_VALUE_LENGTH, mb_strlen($value));
        self::assertSame(str_repeat('ä', AuditContextHeaderListener::MAX_HEADER_VALUE_LENGTH), $value);
    }

    public function testEmptyHeaderIsSkipped(): void
    {
        $request = new Request();
        $request->headers->set('x-audit-context', '   ');

        $this->dispatch([new SampleController(), 'withHeader'], $request);

        self::assertFalse($request->attributes->has(AuditContextHeaderListener::REQUEST_ATTRIBUTE));
    }

    public function testDoesNothingWhenTheControllerHasNoAttribute(): void
    {
        $request = new Request();
        $request->headers->set('x-audit-context', 'present-but-not-opted-in');

        $this->dispatch([new SampleController(), 'plain'], $request);

        self::assertFalse($request->attributes->has(AuditContextHeaderListener::REQUEST_ATTRIBUTE));
    }

    private function dispatch(callable $controller, Request $request): void
    {
        $event = new ControllerEvent($this->createStub(HttpKernelInterface::class), $controller, $request, HttpKernelInterface::MAIN_REQUEST);
        (new AuditContextHeaderListener())->onController($event);
    }
}
