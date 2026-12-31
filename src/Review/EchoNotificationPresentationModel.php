<?php
declare( strict_types = 1 );

namespace MediaWiki\Extension\TranslationQA\Review;

use MediaWiki\Extension\Notifications\Formatters\EchoEventPresentationModel;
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
		return $this->msg( 'translationqa-notification-header' )
			->plaintextParams( $this->event->getExtraParam( 'message' ) );
	}

	/** @inheritDoc */
	public function getCompactHeaderMessage() {
		return $this->getHeaderMessage();
	}

	/** @inheritDoc */
	public function getBodyMessage() {
		return $this->msg( 'translationqa-notification-body' );
	}
}
