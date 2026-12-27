<?php
declare( strict_types = 1 );

namespace MediaWiki\Extension\TranslationQA\Evaluation;

enum Verdict: string {
	case OK = 'ok';
	case MEANING = 'meaning';
	case OMISSION = 'omission';
	case SYNTAX = 'syntax';
	case UNTRANSLATED = 'untranslated';
	case LANGUAGE = 'language';
	case NONSENSE = 'nonsense';
	case OTHER = 'other';
	case SOURCE = 'source';
}
