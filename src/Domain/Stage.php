<?php

namespace MediaWiki\Extension\TranslationQA\Domain;

enum Stage: string {
	case SCREENING = 'screening';
	/** Legacy persisted stage; no new requests are scheduled for it. */
	case CONFIRMATION = 'confirmation';
}
