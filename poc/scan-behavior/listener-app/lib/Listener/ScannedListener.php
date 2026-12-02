<?php

declare(strict_types=1);

namespace OCA\PocListener\Listener;

use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\Files\Events\FileScannedEvent;

/**
 * Appends every FileScannedEvent to /tmp/poc-events.log inside the container so
 * the POC can tell apart "the file was discovered" from "the event was emitted".
 */
class ScannedListener implements IEventListener {
	public const LOG = '/tmp/poc-events.log';

	public function handle(Event $event): void {
		if (!$event instanceof FileScannedEvent) {
			return;
		}
		try {
			$line = sprintf(
				"%s\tFileScannedEvent\t%s\n",
				gmdate('c'),
				$event->getAbsolutePath()
			);
			@file_put_contents(self::LOG, $line, FILE_APPEND);
		} catch (\Throwable $e) {
			@file_put_contents(self::LOG, 'LISTENER_ERROR ' . $e->getMessage() . "\n", FILE_APPEND);
		}
	}
}
