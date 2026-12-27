<?php

namespace MediaWiki\Extension\TranslationQA\Domain;

enum ExclusionType {
	case PERMANENT;
	case STALE;
	case UNAVAILABLE;
}
