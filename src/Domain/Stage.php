<?php

namespace MediaWiki\Extension\TranslationQA\Domain;

enum Stage: string {
	case SCREENING = 'screening';
	case CONFIRMATION = 'confirmation';
}
