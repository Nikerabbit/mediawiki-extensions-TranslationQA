<?php

namespace MediaWiki\Extension\TranslationQA\Api;

use MediaWiki\Api\ApiBase;
use MediaWiki\Api\ApiMain;
use MediaWiki\Extension\TranslationQA\Review\BackTranslationService;
use Wikimedia\ParamValidator\ParamValidator;
use Wikimedia\ParamValidator\TypeDef\IntegerDef;

final class ApiBackTranslate extends ApiBase {
	public function __construct(
		ApiMain $main,
		string $action,
		private readonly BackTranslationService $backTranslation,
	) {
		parent::__construct( $main, $action );
	}

	public function execute(): void {
		$this->getMain()->setCacheMode( 'private' );
		$this->getMain()->setCacheMaxAge( 0 );
		$params = $this->extractRequestParams();
		$results = $params['item'] > 0
			? $this->backTranslation->translate( $this->getAuthority(), $params['item'] )
			: [];
		$this->getResult()->addValue( null, $this->getModuleName(), [
			'results' => $results,
		] );
	}

	public function getAllowedParams(): array {
		return [
			'item' => [
				ParamValidator::PARAM_TYPE => 'integer',
				ParamValidator::PARAM_REQUIRED => true,
				IntegerDef::PARAM_MIN => 1,
			],
		];
	}

	public function needsToken(): string {
		return 'csrf';
	}
}
