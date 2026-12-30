<?php

namespace MediaWiki\Extension\TranslationQA\Api;

use MediaWiki\Api\ApiBase;
use MediaWiki\Api\ApiMain;
use MediaWiki\Extension\TranslationQA\Review\FollowUpService;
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
		private readonly FollowUpService $followUp,
	) {
		parent::__construct( $main, $action );
	}

	public function execute(): void {
		$this->getMain()->setCacheMode( 'private' );
		$this->getMain()->setCacheMaxAge( 0 );
		if ( !$this->getRequest()->wasPosted() ) {
			$this->dieWithError( [ 'apierror-mustbeposted', $this->getModuleName() ] );
		}
		$this->requirePostedParameters( [
			'item', 'verdict', 'seconds', 'backtranslated', 'followup', 'expected',
		] );
		$params = $this->extractRequestParams();
		$verdict = HumanReviewVerdict::from( $params['verdict'] );
		$result = null;
		try {
			if ( $params['followup'] === 'none' ) {
				$saved = $this->queue->assess(
					$this->getAuthority(), $params['item'], $verdict, $params['seconds'],
					$params['backtranslated'] === '1', $params['expected']
				);
				if ( $saved ) {
					$result = [ 'success' => true, 'assessmentSaved' => true ];
				}
			} elseif ( $params['expected'] !== null ) {
				$result = $this->followUp->submit(
					$this->getAuthority(), $params['item'], $verdict, $params['expected'],
					$params['seconds'], $params['backtranslated'] === '1', $params['followup']
				);
			}
		} catch ( Throwable ) {
			$result = null;
		}
		if ( !$result ) {
			$this->dieWithError( 'translationqa-assess-unavailable', 'translationqa-assess-unavailable' );
		}
		$this->getResult()->addValue( null, $this->getModuleName(), $result );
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
			'followup' => [
				ParamValidator::PARAM_TYPE => [ 'none', 'edit', 'notify', 'outdate' ],
				ParamValidator::PARAM_DEFAULT => 'none',
				ParamValidator::PARAM_SENSITIVE => true,
			],
			'expected' => [
				ParamValidator::PARAM_TYPE => [ 'none', ...array_column( HumanReviewVerdict::cases(), 'value' ) ],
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
