<?php

namespace MediaWiki\Extension\TranslationQA;

use MediaWiki\Installer\Hook\LoadExtensionSchemaUpdatesHook;
use Override;

class SchemaHooks implements LoadExtensionSchemaUpdatesHook {

	/** @inheritDoc */
	#[Override]
	public function onLoadExtensionSchemaUpdates( $updater ): void {
		$type = $updater->getDB()->getType();
		if ( !in_array( $type, [ 'mysql', 'sqlite', 'postgres' ], true ) ) {
			return;
		}

		foreach ( [
			'tqa_scan',
			'tqa_item',
			'tqa_request',
			'tqa_member',
			'tqa_decision',
			'tqa_request_revision',
			'tqa_human_review',
			'tqa_action',
		] as $table ) {
			$updater->addExtensionTable( $table, __DIR__ . "/../sql/$type/$table.sql" );
		}

		// SQLite and PostgreSQL already store group IDs without a length limit.
		if ( $type === 'mysql' ) {
			$updater->modifyExtensionField(
				'tqa_item',
				'tqi_group',
				__DIR__ . '/../sql/mysql/patch-tqa_item-widen-group.sql'
			);
		}

		$updater->addExtensionField(
			'tqa_request',
			'tqr_correlation',
			__DIR__ . "/../sql/$type/patch-tqa_request-add-correlation.sql"
		);
		$updater->addExtensionField(
			'tqa_request',
			'tqr_batch',
			__DIR__ . "/../sql/$type/patch-tqa_request-add-batch.sql"
		);
		$updater->addExtensionIndex(
			'tqa_request',
			'tqr_correlation',
			__DIR__ . "/../sql/$type/patch-tqa_request-add-correlation-index.sql"
		);
	}
}
