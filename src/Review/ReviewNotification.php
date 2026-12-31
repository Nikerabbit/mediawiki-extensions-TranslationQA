<?php
declare( strict_types = 1 );

namespace MediaWiki\Extension\TranslationQA\Review;

use MediaWiki\Notification\Notification;
use MediaWiki\Notification\TitleAware;
use MediaWiki\Page\PageIdentity;

/** A system notification about a translation, with no individual sender. */
final class ReviewNotification extends Notification implements TitleAware {
	/**
	 * @param PageIdentity $page
	 * @param array<string,int|string> $properties
	 */
	public function __construct( private readonly PageIdentity $page, array $properties ) {
		parent::__construct( ReviewNotificationService::NOTIFICATION_TYPE, $properties );
	}

	public function getTitle(): PageIdentity {
		return $this->page;
	}
}
