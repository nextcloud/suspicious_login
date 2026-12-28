<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\SuspiciousLogin\Tests\Unit\Db;

use ChristophWurst\Nextcloud\Testing\DatabaseTransaction;
use ChristophWurst\Nextcloud\Testing\TestCase;
use OCA\SuspiciousLogin\Db\Model;
use OCA\SuspiciousLogin\Db\ModelMapper;
use OCA\SuspiciousLogin\Service\Ipv4Strategy;
use OCA\SuspiciousLogin\Service\IpV6Strategy;
use OCP\IDBConnection;
use OCP\Server;

class ModelMapperTest extends TestCase {
	use DatabaseTransaction;

	private ModelMapper $mapper;

	#[\Override]
	protected function setUp(): void {
		parent::setUp();

		$db = Server::get(IDBConnection::class);
		$this->mapper = new ModelMapper($db);
		$db->getQueryBuilder()->delete($this->mapper->getTableName())->executeStatement();
	}

	private function insertModel(int $createdAt, string $addressType): int {
		$model = new Model();
		$model->setCreatedAt($createdAt);
		$model->setAddressType($addressType);

		return $this->mapper->insert($model)->getId();
	}

	public function testModelsWithTheSameTimestampAreEitherMostRecentOrOld(): void {
		$first = $this->insertModel(1000, Ipv4Strategy::getTypeName());
		$second = $this->insertModel(1000, Ipv4Strategy::getTypeName());
		$third = $this->insertModel(1000, Ipv4Strategy::getTypeName());
		$older = $this->insertModel(900, Ipv4Strategy::getTypeName());
		$this->insertModel(800, IpV6Strategy::getTypeName());

		$mostRecent = $this->mapper->findMostRecent(2, Ipv4Strategy::getTypeName());
		$old = $this->mapper->findOld(2, Ipv4Strategy::getTypeName());

		self::assertSame([$third, $second], array_column($mostRecent, 'id'));
		self::assertSame([$first, $older], array_column($old, 'id'));
	}
}
