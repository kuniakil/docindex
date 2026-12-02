<?php

declare(strict_types=1);

namespace OCA\PocListener\AppInfo;

use OCP\AppFramework\App;
use OCP\AppFramework\Bootstrap\IBootContext;
use OCP\AppFramework\Bootstrap\IBootstrap;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use OCP\Files\Events\FileScannedEvent;
use OCA\PocListener\Listener\ScannedListener;

class Application extends App implements IBootstrap {
	public const APP_ID = 'poclistener';

	public function __construct(array $params = []) {
		parent::__construct(self::APP_ID, $params);
	}

	public function register(IRegistrationContext $context): void {
		$context->registerEventListener(FileScannedEvent::class, ScannedListener::class);
	}

	public function boot(IBootContext $context): void {
	}
}
