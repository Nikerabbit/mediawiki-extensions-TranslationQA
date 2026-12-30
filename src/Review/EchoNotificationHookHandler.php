<?php
declare( strict_types = 1 );

namespace MediaWiki\Extension\TranslationQA\Review;

/** Registers the optional Echo event without requiring Echo to be installed. */
final class EchoNotificationHookHandler {
	/** @inheritDoc */
	public static function onBeforeCreateEchoEvent(
		array &$notifications,
		array &$notificationCategories,
		array &$notificationIcons
	): void {
		$notificationCategories['translationqa-review'] = [
			'tooltip' => 'translationqa-notification-category',
		];
		$notifications[ReviewNotificationService::NOTIFICATION_TYPE] = [
			'category' => 'translationqa-review',
			'group' => 'neutral',
			'section' => 'message',
			'presentation-model' => EchoNotificationPresentationModel::class,
			'bundle' => [
				'web' => true,
				'expandable' => false,
			],
		];
		$notificationIcons['translationqa-review'] = [
			'path' => 'Translate/resources/images/bell.svg',
		];
	}

	/** Keep each finding and original revision in its own notification bundle.
	 * @inheritDoc
	 */
	public static function onEchoGetBundleRules( object $event, string &$bundleKey ): void {
		if ( $event->getType() !== ReviewNotificationService::NOTIFICATION_TYPE ) {
			return;
		}
		$item = $event->getExtraParam( 'item' );
		$revision = $event->getExtraParam( 'revision' );
		if ( is_int( $item ) && is_int( $revision ) ) {
			$bundleKey = $item . ':' . $revision;
		}
	}
}
