<?php
/**
 * @author Thomas Müller <thomas.mueller@tmit.eu>
 * @author Tom Needham <tom@owncloud.com>

 *
 * @copyright Copyright (c) 2017, ownCloud GmbH
 * @license AGPL-3.0
 *
 * This code is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License, version 3,
 * as published by the Free Software Foundation.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU Affero General Public License for more details.
 *
 * You should have received a copy of the GNU Affero General Public License, version 3,
 * along with this program.  If not, see <http://www.gnu.org/licenses/>
 *
 */

namespace Test\User;

use OC\User\Account;
use OC\User\AccountMapper;
use OC\User\Database;
use OC\User\Sync\BackendUsersIterator;
use OC\User\SyncService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\MultipleObjectsReturnedException;
use OCP\IConfig;
use OCP\ILogger;
use OCP\User\IProvidesHomeBackend;
use OCP\User\IProvidesQuotaBackend;
use OCP\User\IProvidesUserNameBackend;
use OCP\UserInterface;
use Test\TestCase;

// ToDo: phpunit9 createMock will no longer allow an array of interface names.
//       Dummy interfaces have been created here for the tests.
//       Find a better solution.
interface IUserInterfaceWithQuotaBackendTest extends UserInterface, IProvidesQuotaBackend {
}
interface IUserInterfaceWithUserNameBackendTest extends UserInterface, IProvidesUserNameBackend {
}
interface IUserInterfaceWithHomeBackendTest extends UserInterface, IProvidesHomeBackend {
}

class SyncServiceTest extends TestCase {
	/** @var IConfig | \PHPUnit\Framework\MockObject\MockObject */
	private $config;
	/** @var ILogger | \PHPUnit\Framework\MockObject\MockObject */
	private $logger;
	/** @var AccountMapper | \PHPUnit\Framework\MockObject\MockObject */
	private $mapper;

	protected function setUp(): void {
		parent::setUp();

		$this->config = $this->createMock(IConfig::class);
		$this->logger = $this->createMock(ILogger::class);
		$this->mapper = $this->createMock(AccountMapper::class);
	}

	public function testSetupAccount() {
		/** @var UserInterface | IProvidesHomeBackend | \PHPUnit\Framework\MockObject\MockObject $backend */
		$backend = $this->createMock(UserInterface::class);

		$this->config->expects($this->any())->method('getUserKeys')->willReturnMap([
			['user1', 'core', []],
			['user1', 'login', []],
			['user1', 'settings', ['email']],
			['user1', 'files', []],
		]);
		$this->config->expects($this->any())->method('getUserValue')->willReturnMap([
			['user1', 'settings', 'email', '', 'foo@bar.net'],
		]);

		$s = new SyncService($this->config, $this->logger, $this->mapper);
		$a = new Account();
		$a->setUserId('user1');
		$s->syncAccount($a, $backend);

		$this->assertEquals('foo@bar.net', $a->getEmail());
	}

	/**
	 * Pass in a backend that has new users anc check that they accounts are inserted
	 */
	public function testSetupNewAccount() {
		$mapper = $this->createMock(AccountMapper::class);
		// Create a mapper which supports providing a home
		$backend = $this->createMock(UserInterface::class);
		$account = $this->createMock(Account::class);

		$backendUids = ['thisuserhasntbeenseenbefore'];
		$backend->expects($this->once())->method('getUsers')->willReturn($backendUids);

		// We expect the mapper to be called to find the uid
		$this->mapper->expects($this->once())->method('getByUid')->with($backendUids[0])->willThrowException(new DoesNotExistException('entity not found'));

		// Lets provide some config for the user
		$this->config
			->expects($this->exactly(4))
			->method('getUserKeys')
			->withConsecutive(
				[$backendUids[0], 'core'],
				[$backendUids[0], 'login'],
				[$backendUids[0], 'settings'],
				[$backendUids[0], 'files'],
			)
			->willReturnOnConsecutiveCalls([], [], [], []);

		// Pretend we dont update anything
		$account->expects($this->any())->method('getUpdatedFields')->willReturn([]);

		// Then we should try to setup a new account and insert
		$this->mapper->expects($this->once())->method('insert')->with($this->callback(function ($arg) use ($backendUids) {
			return $arg instanceof Account && $arg->getUserId() === $backendUids[0];
		}));

		// Ignore state flag

		$s = new SyncService($this->config, $this->logger, $this->mapper);
		$s->run($backend, new BackendUsersIterator($backend));

		static::invokePrivate($s, 'syncHome', [$account, $backend]);
	}

	/**
	 * Pass in a backend that has new users anc check that they accounts are inserted
	 */
	public function testSetupNewAccountLogsErrorOnException() {
		/** @var UserInterface | \PHPUnit\Framework\MockObject\MockObject $backend */
		$backend = $this->createMock(UserInterface::class);

		$backendUids = ['thisuserhasntbeenseenbefore'];
		$backend->expects($this->once())->method('getUsers')->willReturn($backendUids);

		// We expect the mapper to be called to find the uid but we throw an exception to trigger the error logging path
		$this->mapper->expects($this->once())->method('getByUid')->with($backendUids[0])->willThrowException(new MultipleObjectsReturnedException('Trigger error'));

		// Should log an error in the log and log the exception
		$this->logger->expects($this->once())->method('logException');

		$s = new SyncService($this->config, $this->logger, $this->mapper);
		$s->run($backend, new BackendUsersIterator($backend));
	}

	public function testSyncHomeLogsWhenBackendDiffersFromExisting() {
		/** @var Database | \PHPUnit\Framework\MockObject\MockObject $backend */
		$backend = $this->createMock(Database::class);
		$a = $this->getMockBuilder(Account::class)->setMethods(['getHome'])->getMock();

		// Account returns existing home
		$a->expects($this->exactly(3))->method('getHome')->willReturn('existing');

		// Backend returns a new home
		$backend->expects($this->exactly(3))->method('getHome')->willReturn('newwrongvalue');

		// Should produce an error in the log if backend home different from stored account home
		$this->logger->expects($this->once())->method('error');

		// Run the sync
		$s = new SyncService($this->config, $this->logger, $this->mapper);
		self::invokePrivate($s, 'syncHome', [$a, $backend]);
	}

	/**
	 * A backend-supplied home is not necessarily under the control of the
	 * ownCloud administrator (an LDAP directory can set it per user). Accepting
	 * one that points at the ownCloud code root would hand out read/write access
	 * to the application's own PHP files, so it must be refused before it is
	 * persisted on the account.
	 *
	 * @dataProvider providesHomeOutsideDataDir
	 */
	public function testSyncHomeRefusesHomeOutsideDataDir($home) {
		$this->expectException(\OutOfBoundsException::class);

		/** @var UserInterface | IProvidesHomeBackend | \PHPUnit\Framework\MockObject\MockObject $backend */
		$backend = $this->createMock(IUserInterfaceWithHomeBackendTest::class);
		$backend->expects($this->any())->method('getHome')->willReturn($home);

		$this->config->expects($this->any())
			->method('getSystemValue')
			->willReturnCallback(function ($key, $default = '') {
				if ($key === 'datadirectory') {
					return '/var/www/owncloud/data';
				}
				if ($key === 'user.home_base_dirs') {
					return [];
				}
				return $default;
			});

		$a = $this->getMockBuilder(Account::class)->setMethods(['getHome', 'setHome'])->getMock();
		$a->expects($this->any())->method('getHome')->willReturn('');
		// the malicious home must never reach the account
		$a->expects($this->never())->method('setHome');

		$s = new SyncService($this->config, $this->logger, $this->mapper);
		self::invokePrivate($s, 'syncHome', [$a, $backend]);
	}

	public function providesHomeOutsideDataDir() {
		return [
			'application root' => ['/var/www/owncloud'],
			'apps directory' => ['/var/www/owncloud/apps'],
			'system directory' => ['/etc'],
			'traversal' => ['/var/www/owncloud/data/../../../etc'],
			// an absolute path can carry dot segments anywhere, not just trailing
			'traversal mid-path' => ['/var/www/../../opt'],
			'traversal out of data dir' => ['/var/www/owncloud/data/../../apps'],
			'dot segments' => ['/var/www/./owncloud/./apps'],
			'traversal to root' => ['/..'],
			'dot segments to code root' => ['/var/www/owncloud/data/../.'],
			'prefix sibling' => ['/var/www/owncloud/data-evil'],
		];
	}

	public function testSyncHomeAcceptsHomeInsideDataDir() {
		/** @var UserInterface | IProvidesHomeBackend | \PHPUnit\Framework\MockObject\MockObject $backend */
		$backend = $this->createMock(IUserInterfaceWithHomeBackendTest::class);
		$backend->expects($this->any())->method('getHome')->willReturn('/var/www/owncloud/data/alice');

		$this->config->expects($this->any())
			->method('getSystemValue')
			->willReturnCallback(function ($key, $default = '') {
				if ($key === 'datadirectory') {
					return '/var/www/owncloud/data';
				}
				if ($key === 'user.home_base_dirs') {
					return [];
				}
				return $default;
			});

		$a = $this->getMockBuilder(Account::class)->setMethods(['getHome', 'setHome', 'getUpdatedFields'])->getMock();
		$a->expects($this->any())->method('getHome')->willReturn('');
		$a->expects($this->any())->method('getUpdatedFields')->willReturn([]);
		$a->expects($this->once())->method('setHome')->with('/var/www/owncloud/data/alice');

		$s = new SyncService($this->config, $this->logger, $this->mapper);
		self::invokePrivate($s, 'syncHome', [$a, $backend]);
	}

	/**
	 * A symlink inside the data directory must not be usable to point a home that
	 * looks contained at a location outside of it.
	 */
	public function testSyncHomeRefusesHomeEscapingViaSymlink() {
		$this->expectException(\OutOfBoundsException::class);

		$tmp = \realpath(\sys_get_temp_dir()) . '/oc-synchome-' . \uniqid();
		\mkdir($tmp . '/data', 0777, true);
		\mkdir($tmp . '/apps', 0777, true);
		\symlink($tmp . '/apps', $tmp . '/data/escape');

		try {
			/** @var UserInterface | IProvidesHomeBackend | \PHPUnit\Framework\MockObject\MockObject $backend */
			$backend = $this->createMock(IUserInterfaceWithHomeBackendTest::class);
			$backend->expects($this->any())->method('getHome')->willReturn($tmp . '/data/escape');

			$this->config->expects($this->any())
				->method('getSystemValue')
				->willReturnCallback(function ($key, $default = '') use ($tmp) {
					if ($key === 'datadirectory') {
						return $tmp . '/data';
					}
					if ($key === 'user.home_base_dirs') {
						return [];
					}
					return $default;
				});

			$a = $this->getMockBuilder(Account::class)->setMethods(['getHome', 'setHome'])->getMock();
			$a->expects($this->any())->method('getHome')->willReturn('');
			$a->expects($this->never())->method('setHome');

			$s = new SyncService($this->config, $this->logger, $this->mapper);
			self::invokePrivate($s, 'syncHome', [$a, $backend]);
		} finally {
			\unlink($tmp . '/data/escape');
			\rmdir($tmp . '/apps');
			\rmdir($tmp . '/data');
			\rmdir($tmp);
		}
	}

	/**
	 * A symlinked data directory is a legitimate setup and must keep working: the
	 * home is compared after resolving both sides.
	 */
	public function testSyncHomeAcceptsHomeUnderSymlinkedDataDir() {
		$tmp = \realpath(\sys_get_temp_dir()) . '/oc-synchome-' . \uniqid();
		\mkdir($tmp . '/real-data', 0777, true);
		\symlink($tmp . '/real-data', $tmp . '/data');

		try {
			/** @var UserInterface | IProvidesHomeBackend | \PHPUnit\Framework\MockObject\MockObject $backend */
			$backend = $this->createMock(IUserInterfaceWithHomeBackendTest::class);
			$backend->expects($this->any())->method('getHome')->willReturn($tmp . '/data/alice');

			$this->config->expects($this->any())
				->method('getSystemValue')
				->willReturnCallback(function ($key, $default = '') use ($tmp) {
					if ($key === 'datadirectory') {
						return $tmp . '/data';
					}
					if ($key === 'user.home_base_dirs') {
						return [];
					}
					return $default;
				});

			$a = $this->getMockBuilder(Account::class)->setMethods(['getHome', 'setHome', 'getUpdatedFields'])->getMock();
			$a->expects($this->any())->method('getHome')->willReturn('');
			$a->expects($this->any())->method('getUpdatedFields')->willReturn([]);
			$a->expects($this->once())->method('setHome')->with($tmp . '/data/alice');

			$s = new SyncService($this->config, $this->logger, $this->mapper);
			self::invokePrivate($s, 'syncHome', [$a, $backend]);
		} finally {
			\unlink($tmp . '/data');
			\rmdir($tmp . '/real-data');
			\rmdir($tmp);
		}
	}

	/**
	 * Admins with homes on a separate mount can opt back in explicitly.
	 */
	/**
	 * A base directory that is not usable as one must not widen the check. Values
	 * such as '.' or a relative path normalize to something unrelated to the
	 * intended directory - notably '.' normalizes to the empty string, which used
	 * to make the containment check accept every absolute path.
	 *
	 * @dataProvider providesUnusableBaseDirs
	 */
	public function testSyncHomeRefusesUnusableBaseDir($baseDir) {
		$this->expectException(\OutOfBoundsException::class);

		/** @var UserInterface | IProvidesHomeBackend | \PHPUnit\Framework\MockObject\MockObject $backend */
		$backend = $this->createMock(IUserInterfaceWithHomeBackendTest::class);
		$backend->expects($this->any())->method('getHome')->willReturn('/var/www/owncloud/apps');

		$this->config->expects($this->any())
			->method('getSystemValue')
			->willReturnCallback(function ($key, $default = '') use ($baseDir) {
				if ($key === 'datadirectory') {
					return '/var/www/owncloud/data';
				}
				if ($key === 'user.home_base_dirs') {
					return [$baseDir];
				}
				return $default;
			});

		$a = $this->getMockBuilder(Account::class)->setMethods(['getHome', 'setHome', 'getUpdatedFields'])->getMock();
		$a->expects($this->any())->method('getHome')->willReturn('');
		$a->expects($this->any())->method('getUpdatedFields')->willReturn([]);
		$a->expects($this->never())->method('setHome');

		$s = new SyncService($this->config, $this->logger, $this->mapper);
		self::invokePrivate($s, 'syncHome', [$a, $backend]);
	}

	public function providesUnusableBaseDirs() {
		return [
			'empty' => [''],
			// these normalize to the empty string
			'current directory' => ['.'],
			'current directory with slash' => ['./'],
			'dot segments only' => ['./.'],
			// a relative base dir would resolve against the working directory of
			// whichever process happens to run the check
			'relative' => ['data'],
			'relative with dot' => ['./data'],
			'parent' => ['..'],
			'not a string' => [null],
		];
	}

	public function testSyncHomeAcceptsHomeInConfiguredBaseDir() {
		/** @var UserInterface | IProvidesHomeBackend | \PHPUnit\Framework\MockObject\MockObject $backend */
		$backend = $this->createMock(IUserInterfaceWithHomeBackendTest::class);
		$backend->expects($this->any())->method('getHome')->willReturn('/mnt/nfs/homes/alice');

		$this->config->expects($this->any())
			->method('getSystemValue')
			->willReturnCallback(function ($key, $default = '') {
				if ($key === 'datadirectory') {
					return '/var/www/owncloud/data';
				}
				if ($key === 'user.home_base_dirs') {
					return ['/mnt/nfs/homes'];
				}
				return $default;
			});

		$a = $this->getMockBuilder(Account::class)->setMethods(['getHome', 'setHome', 'getUpdatedFields'])->getMock();
		$a->expects($this->any())->method('getHome')->willReturn('');
		$a->expects($this->any())->method('getUpdatedFields')->willReturn([]);
		$a->expects($this->once())->method('setHome')->with('/mnt/nfs/homes/alice');

		$s = new SyncService($this->config, $this->logger, $this->mapper);
		self::invokePrivate($s, 'syncHome', [$a, $backend]);
	}

	/**
	 */
	public function testTrySyncExistingUserWithOtherBackend() {
		$this->expectException(\InvalidArgumentException::class);

		$uid = 'myTestUser';

		$wrongBackend = new Database();

		$a = $this->getMockBuilder(Account::class)->setMethods(['getBackend'])->getMock();
		$a->expects($this->exactly(2))->method('getBackend')->willReturn('OriginalBackedClass');

		$this->mapper->expects($this->once())->method('getByUid')->with($uid)->willReturn($a);

		$s = new SyncService($this->config, $this->logger, $this->mapper);

		$s->createOrSyncAccount($uid, $wrongBackend);
	}

	public function testAnalyseExistingUsers() {
		$s = new SyncService($this->config, $this->logger, $this->mapper);
		$this->mapper->expects($this->once())
			->method('callForUsers')
			->with($this->callback(function ($param) {
				return \is_callable($param);
			}));
		$backend = $this->createMock(UserInterface::class);
		$result = $s->analyzeExistingUsers($backend, function (): void {
		});
		$this->assertIsArray($result);
		$this->assertCount(2, $result);
	}

	/**
	 * Check accounts are detected if the reappear on the backend
	 */
	public function testReAppearingAccountsAreDetected() {
		$account = $this->getMockBuilder(Account::class)->setMethods(['getBackend', 'getState', 'getUserId'])->getMock();
		$backendClass = 'BackendClass';
		$account->expects($this->once())->method('getBackend')->willReturn($backendClass);
		$backend = $this->createMock(UserInterface::class);
		// The user appears on the backend
		$backend->expects($this->once())->method('userExists')->willReturn(true);
		$account->expects($this->once())->method('getState')->willReturn(false);
		$account->expects($this->exactly(2))->method('getUserId')->willReturn('test');
		$s = new SyncService($this->config, $this->logger, $this->mapper);
		$removed = [];
		$reappeared = [];
		static::invokePrivate($s, 'checkIfAccountReappeared', [$account, &$removed, &$reappeared, $backend, $backendClass]);
		$this->assertCount(0, $removed);
		$this->assertCount(1, $reappeared);
	}

	/**
	 * Check accounts are detected if the disappear from the backend
	 */
	public function testRemovedAccountsAreDetected() {
		$account = $this->getMockBuilder(Account::class)->setMethods(['getBackend', 'getState', 'getUserId'])->getMock();
		$backendClass = 'BackendClass';
		$account->expects($this->once())->method('getBackend')->willReturn($backendClass);
		$backend = $this->createMock(UserInterface::class);
		// The user has been removed
		$backend->expects($this->once())->method('userExists')->willReturn(false);
		$account->expects($this->never())->method('getState')->willReturn(false);
		$account->expects($this->exactly(2))->method('getUserId')->willReturn('test');
		$s = new SyncService($this->config, $this->logger, $this->mapper);
		$removed = [];
		$reappeared = [];
		static::invokePrivate($s, 'checkIfAccountReappeared', [$account, &$removed, &$reappeared, $backend, $backendClass]);
		$this->assertCount(1, $removed);
		$this->assertCount(0, $reappeared);
	}

	public function providesSyncQuota() {
		return [
			[true, null, null, null],
			[true, '1', null, '1'],
			[true, null, '2', '2'],
			[false, null, null, null],
			[false, null, '3', '3'],
		];
	}

	/**
	 * @dataProvider providesSyncQuota
	 * @param $backendProvidesQuota
	 * @param $backendQuota
	 * @param $preferencesQuota
	 * @param $expectedQuota
	 */
	public function testSyncQuota($backendProvidesQuota, $backendQuota, $preferencesQuota, $expectedQuota) {
		/** @var UserInterface | \PHPUnit\Framework\MockObject\MockObject $backend */
		$a = $this->getMockBuilder(Account::class)->setMethods(['setQuota'])->getMock();

		if ($backendProvidesQuota) {
			/** @var IUserInterfaceWithQuotaBackendTest | \PHPUnit\Framework\MockObject\MockObject $backend */
			$backend = $this->createMock(IUserInterfaceWithQuotaBackendTest::class);
			$backend->expects($this->exactly(1))->method('getQuota')->willReturn($backendQuota);
		} else {
			$backend = $this->createMock(UserInterface::class);
		}

		// legacy preferences has a quota value
		if ($preferencesQuota) {
			$this->config->method('getUserKeys')->willReturn(['quota']);
			$this->config->method('getUserValue')->willReturn($preferencesQuota);
		} else {
			$this->config->method('getUserKeys')->willReturn([]);
		}

		// Account gets the existing quota
		if ($expectedQuota) {
			$a->expects($this->exactly(1))->method('setQuota')->with($expectedQuota);
		} else {
			$a->expects($this->never())->method('setQuota');
		}

		$s = new SyncService($this->config, $this->logger, $this->mapper);
		static::invokePrivate($s, 'syncQuota', [$a, $backend]);
	}

	public function testSyncUserName() {
		$a = $this->createMock(Account::class);
		$a->method('__call')->with('getUserId')->willReturn('user1');

		/** @var IUserInterfaceWithUserNameBackendTest | \PHPUnit\Framework\MockObject\MockObject $backend */
		$backend = $this->createMock(IUserInterfaceWithUserNameBackendTest::class);
		$backend->expects($this->once())
			->method('getUserName')
			->willReturn('userName1');

		$this->config->expects($this->once())
			->method('getUserValue')
			->with('user1', 'core', 'username', null)
			->willReturn(null);

		$this->config->expects($this->once())
			->method('setUserValue')
			->with('user1', 'core', 'username', 'userName1');

		$s = new SyncService($this->config, $this->logger, $this->mapper);
		static::invokePrivate($s, 'syncUserName', [$a, $backend]);
	}
}
