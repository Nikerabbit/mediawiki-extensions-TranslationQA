<?php
declare( strict_types = 1 );

namespace MediaWiki\Extension\TranslationQA\Review;

enum ReviewActionType: string {
	case NOTIFY = 'notify';
	case OUTDATE = 'outdate';
}
