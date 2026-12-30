<?php
declare( strict_types = 1 );

namespace MediaWiki\Extension\TranslationQA\Review;

use MediaWiki\Extension\Notifications\Formatters\EchoEventPresentationModel;
use MediaWiki\Extension\Translate\Utilities\Utilities;
use MediaWiki\SpecialPage\SpecialPage;

final class EchoNotificationPresentationModel extends EchoEventPresentationModel {
	/** @inheritDoc */
	public function getIconType() {
		return 'translationqa-review';
	}

	/** @inheritDoc */
	public function getPrimaryLink() {
		return [
			'url' => SpecialPage::getTitleFor( 'Translate' )->getFullURL( [
				'group' => $this->event->getExtraParam( 'group' ),
				'language' => $this->event->getExtraParam( 'language' ),
				'showMessage' => $this->event->getExtraParam( 'message' ),
			] ),
			'label' => $this->msg( 'translationqa-notification-link' ),
		];
	}

	/** @inheritDoc */
	public function getHeaderMessage() {
		return $this->message( 'translationqa-notification-header' );
	}

	/** @inheritDoc */
	public function getCompactHeaderMessage() {
		return $this->message( 'translationqa-notification-header' );
	}

	/** @inheritDoc */
	public function getBodyMessage() {
		return $this->message( 'translationqa-notification-body' );
	}

	/** Localize the category and language for the recipient. */
	private function message( string $key ): \MediaWiki\Message\Message {
		$category = $this->event->getExtraParam( 'category' );
		$language = $this->event->getExtraParam( 'language' );
		$categoryMessage = $this->msg( 'translationqa-verdict-' . $category );
		$languageName = Utilities::getLanguageName( $language, $this->language->getCode() );
		return $this->msg( $key )->params( $categoryMessage, $languageName );
	}
}
