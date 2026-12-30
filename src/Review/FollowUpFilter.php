<?php
declare( strict_types = 1 );

namespace MediaWiki\Extension\TranslationQA\Review;

/** Filter by completed effects across reviewers, even after disclosure is withdrawn. */
enum FollowUpFilter: string {
	case ALL = 'all';
	case NONE = 'none';
	case OUTDATE = 'outdate';
	case NOTIFY = 'notify';
}
