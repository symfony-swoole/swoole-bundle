<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Tests\Unit\Bridge\Blackfire\Profiling;

use PHPUnit\Framework\TestCase;
use Swoole\Http\Response;
use SwooleBundle\SwooleBundle\Bridge\Blackfire\Profiling\BlackfireProfile;
use SwooleBundle\SwooleBundle\Bridge\Blackfire\Profiling\Probe;

final class BlackfireProfileTest extends TestCase
{
    public function testStoppingClosesTheProbeAndSendsItsResponseLineAsAHeader(): void
    {
        $probe = $this->createMock(Probe::class);
        $probe->expects($this->once())->method('close');
        $probe->method('responseLine')->willReturn('Blackfire-Response: continue=true&signature=xyz ');
        $response = $this->createMock(Response::class);
        $response->expects($this->once())
            ->method('header')
            ->with('x-blackfire-response', 'continue=true&signature=xyz')
            ->willReturn(true);

        new BlackfireProfile($probe, enabled: true)->stop($response);
    }

    public function testAProbeThatDidNotProfileIsNotClosed(): void
    {
        $probe = $this->createMock(Probe::class);
        $probe->expects($this->never())->method('close');
        $probe->method('responseLine')->willReturn('Blackfire-Error: 101 Probe not enabled');
        $response = $this->createMock(Response::class);
        $response->expects($this->once())
            ->method('header')
            ->with('x-blackfire-error', '101 Probe not enabled')
            ->willReturn(true);

        new BlackfireProfile($probe, enabled: false)->stop($response);
    }

    public function testAResponseLineThatIsNoHeaderIsNotSent(): void
    {
        $probe = $this->createStub(Probe::class);
        $probe->method('responseLine')->willReturn('');
        $response = $this->createMock(Response::class);
        $response->expects($this->never())->method('header');

        new BlackfireProfile($probe, enabled: true)->stop($response);
    }
}
