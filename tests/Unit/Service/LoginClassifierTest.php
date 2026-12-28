<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2019 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\SuspiciousLogin\Tests\Unit\Service;

use ChristophWurst\Nextcloud\Testing\TestCase;
use OCA\SuspiciousLogin\AuditLog\Operation;
use OCA\SuspiciousLogin\Db\SuspiciousLogin;
use OCA\SuspiciousLogin\Db\SuspiciousLoginMapper;
use OCA\SuspiciousLogin\Service\EstimatorService;
use OCA\SuspiciousLogin\Service\Ipv4Strategy;
use OCA\SuspiciousLogin\Service\LoginClassifier;
use OCA\SuspiciousLogin\Service\TrainingDataConfig;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IRequest;
use OCP\Log\Audit\CriticalActionPerformedEvent;
use Override;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use Psr\Log\LoggerInterface;
use function array_fill;

class LoginClassifierTest extends TestCase {

	/** @var EstimatorService|MockObject */
	private $estimatorService;

	private IRequest&Stub $request;

	/** @var SuspiciousLoginMapper|MockObject */
	private $mapper;

	private LoggerInterface&Stub $logger;

	private ITimeFactory&Stub $timeFactory;

	/** @var IEventDispatcher|MockObject */
	private $dispatcher;
	/** @var LoginClassifier */
	private $classifier;

	#[Override]
	protected function setUp(): void {
		parent::setUp();

		$this->estimatorService = $this->createMock(EstimatorService::class);
		$this->request = $this->createStub(IRequest::class);
		$this->logger = $this->createStub(LoggerInterface::class);
		$this->mapper = $this->createMock(SuspiciousLoginMapper::class);
		$this->timeFactory = $this->createStub(ITimeFactory::class);
		$this->dispatcher = $this->createMock(IEventDispatcher::class);

		$this->classifier = new LoginClassifier(
			$this->estimatorService,
			$this->request,
			$this->logger,
			$this->mapper,
			$this->timeFactory,
			$this->dispatcher
		);
	}

	public function testProcessNotSuspiciousLogsNothing(): void {
		$this->estimatorService->expects(self::once())
			->method('predict')
			->willReturn(true);
		$this->mapper->expects(self::never())
			->method('insert');
		$this->dispatcher->expects(self::never())
			->method('dispatchTyped');

		$this->classifier->process('user', '1.2.3.4');
	}

	public function testProcessLogsAuditEvent(): void {
		$this->timeFactory->method('getTime')->willReturn(1000000);
		$this->estimatorService->expects(self::once())
			->method('predict')
			->willReturn(false);
		$this->mapper->expects(self::once())
			->method('findRelated')
			->willReturn([new SuspiciousLogin()]);
		$this->dispatcher->expects(self::once())
			->method('dispatchTyped')
			->willReturnCallback(function (CriticalActionPerformedEvent $event): void {
				self::assertSame('Suspicious login of user %s from IP address %s detected by the %s model', $event->getLogMessage());
				self::assertSame(['userId' => 'user', 'ip' => '1.2.3.4', 'strategy' => 'ipv4'], $event->getParameters());
				self::assertSame(Operation::LoginDetected->value, $event->getOperation());
			});

		$this->classifier->process('user', '1.2.3.4');
	}

	public function testProcessAlertAlreadySent(): void {
		$this->timeFactory->method('getTime')->willReturn(1000000);
		$this->estimatorService->expects(self::once())
			->method('predict')
			->with('user', '1.2.3.4', self::equalTo(new Ipv4Strategy()))
			->willReturn(false);
		$this->mapper->expects(self::once())
			->method('findRelated')
			->with(
				'user',
				'1.2.3.4',
				self::anything(),
				1000000 - 60 * 60 * 24 * TrainingDataConfig::default()->getThreshold()
			)
			->willReturn([
				new SuspiciousLogin(),
			]);
		$this->dispatcher->expects(self::once())
			->method('dispatchTyped')
			->with(self::isInstanceOf(CriticalActionPerformedEvent::class));

		$this->classifier->process('user', '1.2.3.4');
	}

	public function testProcessTwoDayPeakReached(): void {
		$this->timeFactory->method('getTime')->willReturn(1000000);
		$this->estimatorService->expects(self::once())
			->method('predict')
			->with('user', '1.2.3.4', self::equalTo(new Ipv4Strategy()))
			->willReturn(false);
		$this->mapper->expects(self::once())
			->method('findRelated')
			->with(
				'user',
				'1.2.3.4',
				self::anything(),
				1000000 - 60 * 60 * 24 * TrainingDataConfig::default()->getThreshold()
			)
			->willReturn([]);
		$this->mapper->expects(self::once())
			->method('findRecentByUid')
			->with(
				'user',
				1000000 - 60 * 60 * 24 * 2
			)
			->willReturn(array_fill(0, 25, new SuspiciousLogin()));
		$this->dispatcher->expects(self::once())
			->method('dispatchTyped')
			->with(self::isInstanceOf(CriticalActionPerformedEvent::class));

		$this->classifier->process('user', '1.2.3.4');
	}

	public function testProcessHourlyPeakReached(): void {
		$this->timeFactory->method('getTime')->willReturn(1000000);
		$this->estimatorService->expects(self::once())
			->method('predict')
			->with('user', '1.2.3.4', self::equalTo(new Ipv4Strategy()))
			->willReturn(false);
		$this->mapper->expects(self::exactly(2))
			->method('findRecentByUid')
			->willReturnMap([
				[
					'user',
					1000000 - 60 * 60 * 24 * 2,
					array_fill(0, 7, new SuspiciousLogin())
				],
				[
					'user',
					1000000 - 60 * 60,
					array_fill(0, 5, new SuspiciousLogin())
				]
			]);
		$this->dispatcher->expects(self::once())
			->method('dispatchTyped')
			->with(self::isInstanceOf(CriticalActionPerformedEvent::class));

		$this->classifier->process('user', '1.2.3.4');
	}

	public function testProcessNoPeakReached(): void {
		$this->timeFactory->method('getTime')->willReturn(1000000);
		$this->estimatorService->expects(self::once())
			->method('predict')
			->with('user', '1.2.3.4', self::equalTo(new Ipv4Strategy()))
			->willReturn(false);
		$this->mapper->expects(self::exactly(2))
			->method('findRecentByUid')
			->willReturnMap([
				[
					'user',
					1000000 - 60 * 60 * 24 * 2,
					array_fill(0, 7, new SuspiciousLogin())
				],
				[
					'user',
					1000000 - 60 * 60,
					array_fill(0, 1, new SuspiciousLogin())
				]
			]);
		$this->dispatcher->expects(self::exactly(2))
			->method('dispatchTyped');

		$this->classifier->process('user', '1.2.3.4');
	}

	public function testProcessClassifiesRealPasswordShapedLikeAppPassword(): void {
		// A genuine account password that happens to match the app-password display format.
		$realPassword = 'abcde-fghij-klmno-pqrst-uvwxy';
		$this->request->method('getHeader')
			->willReturnMap([
				['Authorization', 'Basic ' . base64_encode('user:' . $realPassword)],
			]);
		$this->timeFactory->method('getTime')->willReturn(1000000);
		$this->estimatorService->expects(self::once())
			->method('predict')
			->with('user', '1.2.3.4', self::equalTo(new Ipv4Strategy()))
			->willReturn(false);
		$this->mapper->expects(self::once())
			->method('findRelated')
			->willReturn([]);
		$this->mapper->expects(self::exactly(2))
			->method('findRecentByUid')
			->willReturn([]);
		$this->dispatcher->expects(self::exactly(2))
			->method('dispatchTyped');

		$this->classifier->process('user', '1.2.3.4');
	}
}
