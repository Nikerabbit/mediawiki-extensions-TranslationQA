<?php
declare( strict_types = 1 );

namespace MediaWiki\Extension\TranslationQA\Review;

enum OutdateStatus: string {
	case SUCCESS = 'success';
	case UNAVAILABLE = 'unavailable';
	case CLAIMED = 'claimed';
	case FAILED = 'failed';
	case UNCERTAIN = 'uncertain';
}
