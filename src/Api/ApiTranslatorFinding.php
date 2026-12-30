<?php
declare( strict_types = 1 );

namespace MediaWiki\Extension\TranslationQA\Api;

use MediaWiki\Api\ApiBase;
use MediaWiki\Api\ApiMain;
use MediaWiki\Extension\TranslationQA\Review\TranslatorEligibility;
use MediaWiki\Page\PageStore;
use MediaWiki\Title\Title;
use Wikimedia\ParamValidator\ParamValidator;
use Wikimedia\ParamValidator\TypeDef\IntegerDef;
use Wikimedia\Rdbms\IDBAccessObject;

final class ApiTranslatorFinding extends ApiBase {
	public function __construct(
		ApiMain $main,
		string $action,
		private readonly TranslatorEligibility $eligibility,
		private readonly PageStore $pages,
	) {
		parent::__construct( $main, $action );
	}

	public function execute(): void {
		$this->getMain()->setCacheMode( 'private' );
		$this->getMain()->setCacheMaxAge( 0 );
		$params = $this->extractRequestParams();
		$title = Title::newFromText( $params['title'] );
		$finding = null;

		if ( $title && !$title->isExternal() && $title->canExist() ) {
			$page = $this->pages->getPageByReference( $title, IDBAccessObject::READ_LATEST );
			if ( $page ) {
				$translatorFinding = $this->eligibility->find(
					$this->getAuthority(),
					$page->getId(),
					$params['revision']
				);
				if ( $translatorFinding ) {
					$finding = [
						'category' => $translatorFinding->category->value,
						'explanation' => $translatorFinding->explanation,
					];
				}
			}
		}

		$this->getResult()->addValue( null, $this->getModuleName(), [ 'finding' => $finding ] );
	}

	public function getAllowedParams(): array {
		return [
			'title' => [
				ParamValidator::PARAM_TYPE => 'string',
				ParamValidator::PARAM_REQUIRED => true,
			],
			'revision' => [
				ParamValidator::PARAM_TYPE => 'integer',
				ParamValidator::PARAM_REQUIRED => true,
				IntegerDef::PARAM_MIN => 1,
				ApiBase::PARAM_RANGE_ENFORCE => true,
			],
		];
	}
}
