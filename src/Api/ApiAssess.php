<?php

namespace MediaWiki\Extension\TranslationQA\Api;

use MediaWiki\Api\ApiBase;
use MediaWiki\Api\ApiMain;
use MediaWiki\Extension\TranslationQA\Review\HumanReviewVerdict;
use MediaWiki\Extension\TranslationQA\Review\ReviewQueue;
use Throwable;
use Wikimedia\ParamValidator\ParamValidator;
use Wikimedia\ParamValidator\TypeDef\IntegerDef;

final class ApiAssess extends ApiBase {
	public function __construct(
		ApiMain $main,
		string $action,
		private readonly ReviewQueue $queue,
	) {
		parent::__construct( $main, $action );
	}

	public function execute(): void {
		$this->getMain()->setCacheMode( 'private' );
		$this->getMain()->setCacheMaxAge( 0 );
		if ( !$this->getRequest()->wasPosted() ) {
			$this->dieWithError( [ 'apierror-mustbeposted', $this->getModuleName() ] );
		}
		$this->requirePostedParameters( [ 'item', 'verdict', 'seconds', 'backtranslated' ] );
		$params = $this->extractRequestParams();
		try {
			$saved = $this->queue->assess(
				$this->getAuthority(),
				$params['item'],
				HumanReviewVerdict::from( $params['verdict'] ),
				$params['seconds'],
				$params['backtranslated'] === '1'
			);
		} catch ( Throwable ) {
			$saved = false;
		}
		if ( !$saved ) {
			$this->dieWithError( 'translationqa-assess-unavailable', 'translationqa-assess-unavailable' );
		}
		$this->getResult()->addValue( null, $this->getModuleName(), [ 'success' => true ] );
	}

	public function getAllowedParams(): array {
		return [
			'item' => [
				ParamValidator::PARAM_TYPE => 'integer',
				ParamValidator::PARAM_REQUIRED => true,
				ParamValidator::PARAM_SENSITIVE => true,
				IntegerDef::PARAM_MIN => 1,
				ApiBase::PARAM_RANGE_ENFORCE => true,
			],
			'verdict' => [
				ParamValidator::PARAM_TYPE => array_column( HumanReviewVerdict::cases(), 'value' ),
				ParamValidator::PARAM_REQUIRED => true,
				ParamValidator::PARAM_SENSITIVE => true,
			],
			'seconds' => [
				ParamValidator::PARAM_TYPE => 'integer',
				ParamValidator::PARAM_SENSITIVE => true,
				IntegerDef::PARAM_MIN => 0,
				IntegerDef::PARAM_MAX => 2147483647,
				ApiBase::PARAM_RANGE_ENFORCE => true,
			],
			'backtranslated' => [
				ParamValidator::PARAM_TYPE => [ '0', '1' ],
				ParamValidator::PARAM_DEFAULT => '0',
				ParamValidator::PARAM_SENSITIVE => true,
			],
		];
	}

	public function mustBePosted(): bool {
		return true;
	}

	public function isWriteMode(): bool {
		return true;
	}

	public function needsToken(): string {
		return 'csrf';
	}
}
