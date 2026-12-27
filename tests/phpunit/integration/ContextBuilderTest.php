<?php

namespace MediaWiki\Extension\TranslationQA\Tests\Integration;

use MediaWiki\Extension\Translate\MessageGroupProcessing\MessageGroups;
use MediaWiki\Extension\Translate\MessageGroups\MessageGroup;
use MediaWiki\Extension\Translate\Services as TranslateServices;
use MediaWiki\Extension\TranslationQA\Context\ContextBuilder;
use MediaWiki\Extension\TranslationQA\Context\DocumentationExpander;
use MediaWiki\Extension\TranslationQA\Context\DocumentationMetrics;
use MediaWiki\Extension\TranslationQA\Domain\Candidate;
use MediaWiki\Extension\TranslationQA\Domain\Exclusion;
use MediaWiki\Extension\TranslationQA\Domain\ExclusionType;
use MediaWiki\Extension\TranslationQA\Domain\PreparedContext;
use MediaWiki\HookContainer\HookContainer;
use MediaWiki\Revision\RevisionRecord;
use MediaWikiIntegrationTestCase;

/**
 * @covers \MediaWiki\Extension\TranslationQA\Context\ContextBuilder
 * @covers \MediaWiki\Extension\TranslationQA\Context\DocumentationExpander
 * @group Database
 */
class ContextBuilderTest extends MediaWikiIntegrationTestCase {
	protected function setUp(): void {
		parent::setUp();
		$this->overrideConfigValues( [
			'TranslateMessageNamespaces' => [ NS_MEDIAWIKI ],
			'TranslateDocumentationLanguageCode' => 'qqq',
			'TranslateMessageIndex' => 'hash',
		] );
		$this->setTemporaryHook( 'PageSaveComplete', HookContainer::NOOP );
		$group = $this->createStub( MessageGroup::class );
		$group->method( 'getId' )->willReturn( 'test' );
		$group->method( 'getNamespace' )->willReturn( NS_MEDIAWIKI );
		$group->method( 'exists' )->willReturn( true );
		$group->method( 'getKeys' )->willReturn( [ 'Synthetic', 'Synthetic-label', 'Synthetic-fallback' ] );
		MessageGroups::singleton()->overrideGroupsForTesting( [ 'test' => $group ] );
		TranslateServices::getInstance()->getMessageIndex()->rebuild();
	}

	protected function tearDown(): void {
		MessageGroups::singleton()->clearProcessCache();
		parent::tearDown();
	}

	private function save( string $title, string $text ): RevisionRecord {
		$status = $this->editPage( $title, $text );
		$this->assertStatusOK( $status );
		return $status->getNewRevision();
	}

	private function candidate(
		string $sourceText = '  Sample & $1',
		string $translationText = '  Näyte & $1'
	): Candidate {
		$source = $this->save( 'MediaWiki:Synthetic/en', $sourceText );
		$translation = $this->save( 'MediaWiki:Synthetic/fi', $translationText );
		return new Candidate(
			$translation->getPageId(), $translation->getId(), $source->getId(), 1767225600, 'test', 'en', 'fi'
		);
	}

	private function prepare( Candidate $candidate ): PreparedContext|Exclusion {
		/** @var ContextBuilder $builder */
		$builder = $this->getServiceContainer()->getService( 'TranslationQA.Context' );
		return $builder->prepare( $candidate );
	}

	private function denyAnonymousReads( array $titles ): void {
		$this->setTemporaryHook(
			'getUserPermissionsErrors',
			static function ( $title, $user, $action, &$result ) use ( $titles ) {
				if ( $action === 'read' && $user->isAnon() &&
					in_array( $title->getPrefixedText(), $titles, true )
				) {
					$result = [ 'badaccess-group0' ];
					return false;
				}
				return true;
			}
		);
	}

	public function testAbsentDocumentationAndExactByteLimit(): void {
		$text = str_repeat( 'ä', 2048 );
		$candidate = $this->candidate( $text );
		$result = $this->prepare( $candidate );
		$this->assertInstanceOf( PreparedContext::class, $result );
		$this->assertSame( [
			'sourceLanguage' => 'en',
			'language' => 'fi',
			'source' => $text,
			'translation' => '  Näyte & $1',
		], $result->input->fields() );
		$this->assertNull( $result->documentationRevisionId );
		$this->assertNull( $result->omissionCode );
		$this->assertEquals( new Exclusion( ExclusionType::PERMANENT, 'source-oversize' ),
			$this->prepare( $this->candidate( $text . 'ä', 'New synthetic translation' ) ) );
	}

	public function testDocumentationIgnoresLinkedTranslations(): void {
		$candidate = $this->candidate();
		$this->save( 'MediaWiki:Synthetic-label/fi', 'Nimi & <tunnus>' );
		$this->save( 'MediaWiki:Synthetic-fallback/en', 'English fallback' );
		$nested = $this->save( 'Template:Synthetic instruction', "Keep <code>\$1</code> as an identifier." );
		$template = $this->save( 'Template:Babel example',
			"'''Replace “English” with your language name.'''\nLevel {{{1}}}.\n" .
			"{{Synthetic instruction}}<noinclude>Unused</noinclude>" );
		$doc = $this->save( 'MediaWiki:Synthetic/qqq',
			"{{Babel example|basic}}\nClick {{msg-mw|Synthetic-label}}.\n" .
			"For {{msg|Synthetic-fallback}}, keep it short.\n" .
			"See {{msg|Synthetic-fallback}}.\n{{Related|{{#unsupported:sample}}}}\n" .
			"<nowiki>{{#unsupported:literal}}</nowiki><nowiki />" );
		$result = $this->prepare( $candidate );
		$this->assertInstanceOf( PreparedContext::class, $result );
		$this->assertSame(
			"Replace “English” with your language name.\nLevel basic.\nKeep \$1 as an identifier.\n" .
			"Click another message.\nFor another message, keep it short.\n{{#unsupported:literal}}",
			$result->input->fields()['documentation']
		);
		$this->assertSame( [
			$candidate->edit->revisionId, $candidate->sourceRevisionId, $doc->getId(),
			$template->getId(), $nested->getId(),
		], $result->revisionIds );
		$this->save( 'MediaWiki:Synthetic-label/fi', 'Uusi nimi' );
		$updated = $this->prepare( $candidate );
		$this->assertInstanceOf( PreparedContext::class, $updated );
		$this->assertSame( $result->input->fingerprint(), $updated->input->fingerprint() );
	}

	public function testMainNamespaceTransclusionAndInvalidLanguageMarkup(): void {
		$candidate = $this->candidate();
		$this->save( 'MediaWiki:Synthetic-label/fi', 'Synthetic localized reference' );
		$this->save( 'MediaWiki:Synthetic/qqq',
			'Choose {{msg|Synthetic-label|lang=invalid!}}. <span lang="invalid!">Keep $1.</span>' );
		$result = $this->prepare( $candidate );
		$this->assertInstanceOf( PreparedContext::class, $result );
		$this->assertSame( 'Choose another message. Keep $1.', $result->input->fields()['documentation'] );
		$this->assertCount( 3, $result->revisionIds );
		$this->save( 'Synthetic public', 'example' );
		$this->save( 'MediaWiki:Synthetic/qqq', 'Instruction {{:Synthetic public}}' );
		$result = $this->prepare( $candidate );
		$this->assertInstanceOf( PreparedContext::class, $result );
		$this->assertSame( 'Instruction example', $result->input->fields()['documentation'] );
		$this->assertCount( 4, $result->revisionIds );
	}

	public function testRestrictedTemplateAndStaleTranslation(): void {
		$candidate = $this->candidate();
		$template = $this->save( 'Template:Synthetic restricted', 'Restricted synthetic text' );
		$this->getDb()->newUpdateQueryBuilder()
			->update( 'revision' )
			->set( [ 'rev_deleted' => RevisionRecord::DELETED_TEXT ] )
			->where( [ 'rev_id' => $template->getId() ] )
			->caller( __METHOD__ )
			->execute();
		$this->save( 'MediaWiki:Synthetic/qqq', 'Instruction {{Synthetic restricted}}' );
		$result = $this->prepare( $candidate );
		$this->assertInstanceOf( PreparedContext::class, $result );
		$this->assertSame( 'template-unsafe', $result->omissionCode );
		$this->assertArrayNotHasKey( 'documentation', $result->input->fields() );

		$this->save( 'MediaWiki:Synthetic/fi', 'Newer synthetic text' );
		$this->assertEquals( new Exclusion( ExclusionType::STALE, 'translation-changed' ),
			$this->prepare( $candidate ) );
	}

	public function testTemplateDeniedAnonymousReadOmitsOnlyDocumentation(): void {
		$candidate = $this->candidate();
		$this->save( 'Template:Synthetic outer', 'Outer {{Synthetic private}}' );
		$this->save( 'Template:Synthetic private', 'Private instruction' );
		$this->save( 'MediaWiki:Synthetic/qqq', 'Instruction {{Synthetic outer}}' );
		$public = $this->prepare( $candidate );
		$this->assertInstanceOf( PreparedContext::class, $public );
		$this->assertSame( 'Instruction Outer Private instruction', $public->input->fields()['documentation'] );

		$this->denyAnonymousReads( [ 'Template:Synthetic private' ] );
		$result = $this->prepare( $candidate );
		$this->assertInstanceOf( PreparedContext::class, $result );
		$this->assertSame( 'template-unsafe', $result->omissionCode );
		$this->assertSame( '  Sample & $1', $result->input->fields()['source'] );
		$this->assertSame( '  Näyte & $1', $result->input->fields()['translation'] );
		$this->assertArrayNotHasKey( 'documentation', $result->input->fields() );
		$this->assertNull( $result->documentationRevisionId );
		$this->assertSame( [ $candidate->edit->revisionId, $candidate->sourceRevisionId ], $result->revisionIds );
	}

	/** @dataProvider provideDeniedRedirectDependency */
	public function testDeniedRedirectDependencyOmitsDocumentation( string $deniedTitle ): void {
		$candidate = $this->candidate();
		$target = $this->save( 'Template:Synthetic target', 'Public instruction' );
		$middle = $this->save( 'Template:Synthetic middle', '#REDIRECT [[Template:Synthetic target]]' );
		$redirect = $this->save( 'Template:Synthetic redirect', '#REDIRECT [[Template:Synthetic middle]]' );
		$this->save( 'MediaWiki:Synthetic/qqq', 'Instruction {{Synthetic redirect}}' );

		$public = $this->prepare( $candidate );
		$this->assertInstanceOf( PreparedContext::class, $public );
		$this->assertSame( 'Instruction Public instruction', $public->input->fields()['documentation'] );
		foreach ( [ $target, $middle, $redirect ] as $revision ) {
			$this->assertContains( $revision->getId(), $public->revisionIds );
		}

		$this->denyAnonymousReads( [ $deniedTitle ] );
		$result = $this->prepare( $candidate );
		$this->assertInstanceOf( PreparedContext::class, $result );
		$this->assertSame( 'template-unsafe', $result->omissionCode );
		$this->assertArrayNotHasKey( 'documentation', $result->input->fields() );
		$this->assertSame( [ $candidate->edit->revisionId, $candidate->sourceRevisionId ], $result->revisionIds );
	}

	public static function provideDeniedRedirectDependency(): array {
		return [
			'redirect' => [ 'Template:Synthetic redirect' ],
			'intermediate redirect' => [ 'Template:Synthetic middle' ],
			'target' => [ 'Template:Synthetic target' ],
		];
	}

	public function testSkippedAndMissingTemplatesDoNotRequireReadAccess(): void {
		$candidate = $this->candidate();
		$this->save( 'Template:Identical', 'Ignored' );
		$this->save( 'Template:Related', 'Ignored' );
		$this->save( 'Template:Msg', 'Ignored' );
		$this->save( 'Template:Synthetic skipped', 'Ignored' );
		$this->save( 'MediaWiki:Synthetic/qqq',
			'Keep {{msg|Synthetic-label}}. {{Identical}} {{Related}} ' .
			'{{Synthetic skipped}} {{Missing QA helper}}' );
		$this->setTemporaryHook(
			'BeforeParserFetchTemplateRevisionRecord',
			static function ( $contextTitle, $title, &$skip, &$revision ) {
				if ( $title->getPrefixedText() === 'Template:Synthetic skipped' ) {
					$skip = true;
				}
			}
		);
		$this->denyAnonymousReads( [
			'Template:Identical', 'Template:Related', 'Template:Msg', 'Template:Synthetic skipped',
			'Template:Missing QA helper',
		] );
		$result = $this->prepare( $candidate );
		$this->assertInstanceOf( PreparedContext::class, $result );
		$this->assertNull( $result->omissionCode );
		$this->assertSame( 'Keep another message.', $result->input->fields()['documentation'] );
	}

	public function testDisabledDocumentation(): void {
		$this->overrideConfigValue( 'TranslateDocumentationLanguageCode', false );
		$candidate = $this->candidate();
		$this->save( 'MediaWiki:Synthetic/qqq', 'Disabled' );
		$result = $this->prepare( $candidate );
		$this->assertInstanceOf( PreparedContext::class, $result );
		$this->assertNull( $result->documentationRevisionId );
		$this->assertArrayNotHasKey( 'documentation', $result->input->fields() );
	}

	public function testTemplateArgumentsAndRecursionLimit(): void {
		$candidate = $this->candidate();
		$this->save( 'Template:Instruction', '{{ucfirst:{{{verb|keep}}}}} {{{item|this}}}.' );
		$this->save( 'MediaWiki:Synthetic/qqq', '{{Instruction|item=$1}} <nowiki>&amp; <br></nowiki>' );
		$result = $this->prepare( $candidate );
		$this->assertInstanceOf( PreparedContext::class, $result );
		$this->assertSame( 'Keep $1. &amp; <br>', $result->input->fields()['documentation'] );

		$this->save( 'Template:Instruction', '{{Instruction}}' );
		$result = $this->prepare( $candidate );
		$this->assertInstanceOf( PreparedContext::class, $result );
		$this->assertSame( 'template-loop', $result->omissionCode );
		$this->assertCount( 2, $result->revisionIds );
	}

	public function testOptionalTemplatesAndNavigation(): void {
		$doc = $this->save( 'MediaWiki:Synthetic/qqq',
			'<strong class="error">Attention!</strong> Keep $1. {{Missing QA helper}}' .
			"\nFollowed by {{msg-osm|Next}}.\nSee also:\n* {{msg-osm|Other}}" );
		$services = $this->getServiceContainer();
		$page = $services->getPageStore()->getPageById( $doc->getPageId() );
		/** @var ContextBuilder $builder */
		$builder = $services->getService( 'TranslationQA.Context' );
		$metrics = new DocumentationMetrics();
		[ $text ] = $builder->expandDocumentation( $page, $doc->getId(), $metrics );
		$this->assertSame( "Attention! Keep \$1.\nFollowed by another message.", $text );
		$warnings = $metrics->report()['warnings'];
		$this->assertSame( [ 'template-missing' => 1 ], $warnings );
		$this->assertSame( '', DocumentationExpander::clean( "See also:\n* ⟦ref⟧" ) );
		$this->assertSame( "See also:\n* Example", DocumentationExpander::clean( "See also:\n* Example" ) );
	}

	public function testCleaningPreservesLiteralAnglesAndProtectedExamples(): void {
		$text = "Use when count <5. Never translate X.\nAddress <user> and <code>.\n" .
			"<strong>Attention!</strong> Keep <code>\$1</code>.\n" .
			"<span>Address <user>.</span>\n" .
			"<nowiki>See ⟦ref⟧ <span>literal</span> &amp;</nowiki>\n" .
			"<pre>'''Keep''' <user> &amp;</pre>\nSee also:\n* ⟦ref⟧";
		$this->assertSame(
			"Use when count <5. Never translate X.\nAddress <user> and <code>.\n" .
			"Attention! Keep \$1.\n<span>Address <user>.</span>\n" .
			"See ⟦ref⟧ <span>literal</span> &amp;\n'''Keep''' <user> &amp;",
			DocumentationExpander::clean( $text )
		);
	}

	public function testDocumentationPreservesLiteralAngles(): void {
		$candidate = $this->candidate();
		$this->save( 'MediaWiki:Synthetic/qqq', 'Use when count <5. Never translate X. Address <user>.' );
		$result = $this->prepare( $candidate );
		$this->assertInstanceOf( PreparedContext::class, $result );
		$this->assertSame( 'Use when count <5. Never translate X. Address <user>.',
			$result->input->fields()['documentation'] );
	}

	public function testHistoricalDocumentation(): void {
		$old = $this->save( 'MediaWiki:Synthetic/qqq', 'Old {{msg|Synthetic-label}}' );
		$this->save( 'MediaWiki:Synthetic/qqq', 'Current' );
		$this->save( 'MediaWiki:Synthetic-label/fi', 'Label' );
		$services = $this->getServiceContainer();
		$page = $services->getPageStore()->getPageById( $old->getPageId() );
		/** @var ContextBuilder $builder */
		$builder = $services->getService( 'TranslationQA.Context' );
		$metrics = new DocumentationMetrics();
		[ $text ] = $builder->expandDocumentation( $page, $old->getId(), $metrics );
		$this->assertSame( 'Old another message', $text );
	}

	public function testDocumentationByteLimits(): void {
		$candidate = $this->candidate();
		$this->save( 'MediaWiki:Synthetic/qqq', str_repeat( 'ä', 8193 ) );
		$result = $this->prepare( $candidate );
		$this->assertInstanceOf( PreparedContext::class, $result );
		$this->assertSame( 'documentation-raw-oversize', $result->omissionCode );
		$this->save( 'MediaWiki:Synthetic/qqq', str_repeat( 'ä', 1025 ) );
		$result = $this->prepare( $candidate );
		$this->assertInstanceOf( PreparedContext::class, $result );
		$this->assertSame( 'documentation-clean-oversize', $result->omissionCode );
		$this->save( 'Template:Synthetic repeat', str_repeat( 'ä', 8192 ) );
		$this->save( 'MediaWiki:Synthetic/qqq', str_repeat( '{{Synthetic repeat}}', 5 ) );
		$result = $this->prepare( $candidate );
		$this->assertInstanceOf( PreparedContext::class, $result );
		$this->assertSame( 'documentation-expanded-oversize', $result->omissionCode );
	}
}
