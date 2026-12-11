<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\SuspiciousLogin\Tests\Unit\AuditLog;

use ChristophWurst\Nextcloud\Testing\TestCase;
use OCA\SuspiciousLogin\AuditLog\Operation;

class OperationTest extends TestCase {

	public function testOperationIdsMatchServerFormat(): void {
		foreach (Operation::cases() as $operation) {
			$this->assertMatchesRegularExpression('/^[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*$/', $operation->value);
		}
	}

	public function testEventCarriesMessageParametersAndOperation(): void {
		$event = Operation::LoginDetected->event('Message %s', ['userId' => 'alice']);

		$this->assertSame('Message %s', $event->getLogMessage());
		$this->assertSame(['userId' => 'alice'], $event->getParameters());
		$this->assertFalse($event->getObfuscateParameters());
		$this->assertSame(Operation::LoginDetected->value, $event->getOperation());
	}

	public function testNullParameterBecomesEmptyString(): void {
		$event = Operation::LoginDetected->event('Message %s', ['userId' => null]);

		$this->assertSame(['userId' => ''], $event->getParameters());
	}

}
