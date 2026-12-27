<?php

namespace MediaWiki\Extension\TranslationQA\Context;

use MediaWiki\Page\PageRecord;
use MediaWiki\Parser\Parser;
use MediaWiki\Parser\ParserOptions;
use MediaWiki\Permissions\Authority;
use MediaWiki\Title\Title;

/** Preprocess documentation with MediaWiki, suppressing navigation templates. */
final class DocumentationExpander {
	private const REFERENCE = '⟦ref⟧';

	/** @var list<int> */
	private array $revisions = [];

	public function __construct(
		private readonly Parser $parser,
		private readonly int $expandedBytes,
		private readonly Authority $anonymous,
	) {
	}

	public function expand(
		string $text, PageRecord $page, int $revision,
		?DocumentationMetrics $metrics = null
	): string {
		$options = ParserOptions::newFromAnon();
		$options->setAllowSpecialInclusion( false );
		$options->setMaxIncludeSize( $this->expandedBytes );
		$fetch = $options->getTemplateCallback();
		$options->setTemplateCallback( fn ( Title $title ) => $this->template( $title, $fetch, $metrics ) );

		$output = $this->parser->preprocess( $text, $page, $options, $revision );
		$failure = null;
		foreach ( $this->parser->getOutput()->getWarningMsgs() as $warning ) {
			$key = $warning->getKey();
			$metrics?->warn( $key );
			$failure ??= match ( $key ) {
				'post-expand-template-inclusion-warning', 'post-expand-template-argument-warning'
					=> 'documentation-expanded-oversize',
				'template-loop-warning' => 'template-loop',
				'node-count-exceeded-warning' => 'parser-node-limit',
				'expansion-depth-exceeded-warning' => 'parser-depth-limit',
				default => null,
			};
		}
		if ( $failure !== null ) {
			throw new DocumentationOmitted( $failure );
		}
		$metrics?->measure( 'expanded', strlen( $output ) );
		if ( strlen( $output ) > $this->expandedBytes ) {
			throw new DocumentationOmitted( 'documentation-expanded-oversize' );
		}
		return $output;
	}

	/** @return list<int> */
	public function revisionIds(): array {
		return $this->revisions;
	}

	private function template( Title $title, callable $fetch, ?DocumentationMetrics $metrics ): array {
		$name = $title->inNamespace( NS_TEMPLATE ) ? strtolower( $title->getDBkey() ) : '';
		if ( $name === 'identical' || $name === 'related' ) {
			return [ 'text' => '' ];
		}
		if ( $name === 'msg' || str_starts_with( $name, 'msg-' ) ) {
			return [ 'text' => self::REFERENCE ];
		}
		$template = $fetch( $title, $this->parser );
		if ( !empty( $template['revision-record'] ) && $template['revision-record']->getVisibility() !== 0 ) {
			throw new DocumentationOmitted( 'template-unsafe' );
		}
		if ( !is_string( $template['text'] ) ) {
			$metrics?->warn( 'template-missing' );
			return [ 'text' => '' ];
		}
		foreach ( $template['deps'] ?? [] as $dependency ) {
			if ( !$this->anonymous->authorizeRead( 'read', $dependency['title'] ) ) {
				throw new DocumentationOmitted( 'template-unsafe' );
			}
			if ( $dependency['rev_id'] > 0 ) {
				$this->revisions[] = (int)$dependency['rev_id'];
			}
		}
		return $template;
	}

	public static function clean( string $text ): string {
		// Protect literal examples from presentation and navigation cleanup.
		$literals = [];
		$protect = static function ( array $match ) use ( &$literals ) {
			$marker = "\x01" . count( $literals ) . "\x02";
			$literals[$marker] = $match[2];
			return $marker;
		};
		$text = preg_replace_callback( '~<(nowiki|pre)>(.*?)</\1>~is', $protect,
			str_replace( [ "\x01", "\x02" ], '', $text ) );
		$text = preg_replace( [
			'~(?ms)^\{\|[^\n]*\n(?=[^\n]*\n!scope="col"\| Nr\.\n!scope="col"\| Short (?:month|weekday) name).*?^\|\}~',
			'~<div class="ts-Identical [^"]*".*?</div>\s*</div>\s*</div>\s*----~is',
			'~For other messages relating to this module, see:.*?(?=</div>)~is',
			'~\[\[(?:Category|File|Image):[^\[\]]*\]\]~i',
			"~'{2,5}~",
		], '', $text );
		$text = preg_replace( '~<(span|strong)\b[^>]*class="[^"]*\bts-msg\b[^"]*"[^>]*>.*?</\1>~is',
			self::REFERENCE, $text );
		$text = preg_replace( '~</?(?:div|p|br)\b[^>]*>~i', "\n", $text );
		$text = preg_replace( '~<nowiki\s*/\s*>~i', '', $text );
		$text = preg_replace(
			'~<(span|strong|em|b|i|code)(?:\s+[^>]*)?>([^<\n]*)</\1\s*>~i',
			'$2', $text
		);
		$text = preg_replace( '~\[(?:https?:)?//[^\s\]]+(?:\s+([^\]]*))?\]~i', '$1', $text );
		$lines = [];
		foreach ( explode( "\n", $text ) as $line ) {
			$line = trim( $line );
			if ( self::isNavigation( $line ) ) {
				continue;
			}
			$line = preg_replace( '~⟦ref⟧(?:,\s*(?:or )?⟦ref⟧)+~', self::REFERENCE, $line );
			$lines[] = str_replace( self::REFERENCE, 'another message', $line );
		}
		while ( $lines && preg_match( '~^(?:see(?: also)?|compare|related messages|used in):$~i', end( $lines ) ) ) {
			array_pop( $lines );
		}
		return trim( strtr( html_entity_decode( implode( "\n", $lines ), ENT_QUOTES | ENT_HTML5 ), $literals ) );
	}

	private static function isNavigation( string $line ): bool {
		$labels = [ '', '----', 'Messages related to this group:', 'Refers to ' . self::REFERENCE . '.' ];
		$action = '~^(?:For the corresponding (?:action to this user right|user right to this action),'
			. '|\*{1,2} ⟦ref⟧ \(optional)~';
		$references = '~^[*#:; \x27-]*(?:(?:see(?: also)?|compare(?: with)?|related(?: messages)?'
			. '|similar to|cf\.?)[: ]*)?(?:⟦ref⟧[\s,./:;\x27-]*(?:(?:and|or) )?)+$~i';
		return in_array( $line, $labels, true ) || preg_match( $action, $line ) || preg_match( $references, $line );
	}
}
