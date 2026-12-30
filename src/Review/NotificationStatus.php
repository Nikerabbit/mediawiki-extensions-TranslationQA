<?php
declare( strict_types = 1 );

namespace MediaWiki\Extension\TranslationQA\Review;

enum NotificationStatus: string {
	case UNAVAILABLE = 'unavailable';
	case SKIPPED = 'skipped';
	case CLAIMED = 'claimed';
	case PENDING = 'pending';
	case ACCEPTED = 'accepted';
}
