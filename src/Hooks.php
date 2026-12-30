<?php
declare( strict_types = 1 );

namespace MediaWiki\Extension\TranslationQA;

use MediaWiki\Output\Hook\BeforePageDisplayHook;

final class Hooks implements BeforePageDisplayHook {
	/** @inheritDoc */
	public function onBeforePageDisplay( $out, $skin ): void {
		if ( $out->getTitle()?->isSpecial( 'Translate' ) &&
			$out->getConfig()->get( 'TranslationQAReviewEnabled' ) &&
			$out->getConfig()->get( 'TranslationQAMode' ) === 'live'
		) {
			$out->addModules( 'ext.translationQA.translatorNotice' );
		}
	}
}
