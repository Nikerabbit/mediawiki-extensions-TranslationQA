<?php

namespace MediaWiki\Extension\TranslationQA\Context;

use Closure;
use MediaWiki\Extension\Translate\MessageLoading\MessageHandle;
use MediaWiki\Parser\PPNode;
use MediaWiki\Parser\PPNode_Hash_Text;
use MediaWiki\Parser\PPNode_Hash_Tree;
use MediaWiki\Parser\Preprocessor;
use MediaWiki\Title\Title;

/** Expand a subset of wikitext using only individually authorized, current local revisions. */
final class DocumentationExpander {
	private const REFERENCE = '⟦ref⟧';
	private const MAX_DEPTH = 12;
	private const MAX_NODES = 4096;
	private const MAX_TEMPLATES = 64;

	/** @var list<int> */
	private array $revisions = [];
	private int $nodes = 0;
	private int $templates = 0;

	/**
	 * @param Preprocessor $preprocessor
	 * @param Closure $readTemplate Returns text and revision ID for a local template, or null
	 * @param Closure $readReference Returns text and revision ID for a localized message, or null
	 * @param string $language
	 * @param int $expandedBytes
	 */
	public function __construct(
		private readonly Preprocessor $preprocessor,
		private readonly Closure $readTemplate,
		private readonly Closure $readReference,
		private readonly string $language,
		private readonly int $expandedBytes,
	) {
	}

	public function expand( string $text ): string {
		return $this->expandText( $text, [], 0, 0 );
	}

	/** @return list<int> */
	public function revisionIds(): array {
		return $this->revisions;
	}

	private function expandText( string $text, array $parameters, int $depth, int $flags ): string {
		if ( $depth > self::MAX_DEPTH ) {
			throw new DocumentationOmitted( 'documentation-expansion-limit' );
		}
		// Form the syntax tree only. PPFrame expansion would run arbitrary parser hooks.
		$tree = $this->preprocessor->preprocessToObj( $text, $flags | Preprocessor::DOM_UNCACHED );
		return $this->children( $tree, $parameters, $depth );
	}

	private function children( PPNode $parent, array $parameters, int $depth ): string {
		$result = '';
		for ( $node = $parent->getFirstChild(); $node; $node = $node->getNextSibling() ) {
			$part = $this->node( $node, $parameters, $depth );
			if ( strlen( $result ) + strlen( $part ) > $this->expandedBytes ) {
				throw new DocumentationOmitted( 'documentation-expanded-oversize' );
			}
			$result .= $part;
		}
		return $result;
	}

	private function node( PPNode $node, array $parameters, int $depth ): string {
		if ( ++$this->nodes > self::MAX_NODES || $depth > self::MAX_DEPTH ) {
			throw new DocumentationOmitted( 'documentation-expansion-limit' );
		}
		return match ( $node->getName() ) {
			'#text' => $node instanceof PPNode_Hash_Text ? $node->value : (string)$node,
			'comment', 'ignore', '@i', '@level' => '',
			'h', 'heading' => $this->children( $node, $parameters, $depth + 1 ),
			'ext' => $this->extensionTag( $node ),
			'template', 'tplarg' => $node instanceof PPNode_Hash_Tree
				? $this->template( $node, $parameters, $depth )
				: throw new DocumentationOmitted( 'documentation-unsupported' ),
			default => throw new DocumentationOmitted( 'documentation-unsupported' ),
		};
	}

	private function extensionTag( PPNode $node ): string {
		$tag = $node->splitExt();
		$name = strtolower( $this->children( $tag['name'], [], 0 ) );
		if ( $name === 'templatestyles' ) {
			return '';
		}
		if ( $name !== 'nowiki' && $name !== 'pre' ) {
			throw new DocumentationOmitted( 'documentation-tag-unsupported' );
		}
		if ( !isset( $tag['inner'] ) ) {
			return '';
		}
		// Keep literal entities intact through the final entity decoding step.
		$literal = $this->children( $tag['inner'], [], 0 );
		return "<$name>" . str_replace( '&', '&amp;', $literal ) . "</$name>";
	}

	private function template( PPNode_Hash_Tree $node, array $parameters, int $depth ): string {
		if ( ++$this->templates > self::MAX_TEMPLATES ) {
			throw new DocumentationOmitted( 'documentation-expansion-limit' );
		}
		$parts = $node->splitTemplate();
		$name = trim( $this->children( $parts['title'], $parameters, $depth + 1 ) );
		$arguments = $parts['parts'];
		if ( $node->getName() === 'tplarg' ) {
			if ( isset( $parameters[$name] ) ) {
				return $parameters[$name];
			}
			if ( !$arguments->getLength() ) {
				return '';
			}
			$default = $arguments->item( 0 )->splitArg();
			return $this->children( $default['value'], $parameters, $depth + 1 );
		}
		$normalized = strtolower( str_replace( '_', ' ', $name ) );
		if ( in_array( $normalized, [ 'identical', 'related' ], true ) ) {
			return '';
		}

		$args = [];
		for ( $i = 0; $i < $arguments->getLength(); $i++ ) {
			$part = $arguments->item( $i );
			$arg = $part->splitArg();
			$key = $arg['index'] !== '' ? $arg['index']
				: trim( $this->children( $arg['name'], $parameters, $depth + 1 ) );
			$value = isset( $arg['value'] ) ? $this->children( $arg['value'], $parameters, $depth + 1 ) : '';
			$args[$key] = $arg['index'] !== '' ? $value : trim( $value );
		}
		if ( in_array( $normalized, [ 'msg', 'msg-mw' ], true ) ) {
			return $this->reference( $args );
		}

		// Disallow parser functions, explicit non-template namespaces, interwiki and fragment targets.
		$title = Title::newFromText( $name, NS_TEMPLATE );
		if ( !$title || !$title->inNamespace( NS_TEMPLATE ) || $title->isExternal() ||
			$title->getFragment() !== '' ||
			( str_contains( $name, ':' ) && !preg_match( '/^Template:[^:]+$/iD', $name ) )
		) {
			throw new DocumentationOmitted( 'template-unsupported' );
		}
		$template = ( $this->readTemplate )( $title );
		if ( !$template ) {
			throw new DocumentationOmitted( 'template-missing' );
		}
		[ $text, $revision ] = $template;
		$this->revisions[] = $revision;
		return $this->expandText( $text, $args, $depth + 1, Preprocessor::DOM_FOR_INCLUSION );
	}

	private function reference( array $args ): string {
		$key = trim( $args[1] ?? '' );
		if ( $key === '' || preg_match( '~[:#{}<>\[\]|]~', $key ) ||
			array_diff_key( $args, [ 1 => true, 2 => true, 'notext' => true ] ) ||
			!empty( $args['notext'] )
		) {
			return self::REFERENCE;
		}
		$title = Title::newFromText( "$key/$this->language", NS_MEDIAWIKI );
		if ( !$title || !$title->inNamespace( NS_MEDIAWIKI ) || $title->isExternal() ||
			$title->getFragment() !== ''
		) {
			return self::REFERENCE;
		}
		$handle = new MessageHandle( $title );
		if ( !$handle->isMessageNamespace() || $handle->getCode() !== $this->language || !$handle->getGroupIds() ) {
			return self::REFERENCE;
		}
		$reference = ( $this->readReference )( $title );
		if ( !$reference || trim( $reference[0] ) === '' || MessageHandle::hasFuzzyString( $reference[0] ) ) {
			return self::REFERENCE;
		}
		$this->revisions[] = $reference[1];
		return '“<nowiki>' . htmlspecialchars( $reference[0], ENT_QUOTES | ENT_HTML5 ) . '</nowiki>”';
	}

	public static function clean( string $text ): string {
		// Protect examples and inserted messages from presentation and navigation cleanup.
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
		$text = preg_replace( '~<(span|strong)\b[^>]*class="[^"]*\b(?:ts-msg|error)\b[^"]*"[^>]*>.*?</\1>~is',
			self::REFERENCE, $text );
		$text = preg_replace( '~</?(?:div|p|br)\b[^>]*>~i', "\n", $text );
		$text = preg_replace( '~\[(?:https?:)?//[^\s\]]+(?:\s+([^\]]*))?\]~i', '$1', $text );
		$lines = [];
		foreach ( explode( "\n", strip_tags( $text ) ) as $line ) {
			$line = trim( $line );
			if ( self::isNavigation( $line ) ) {
				continue;
			}
			$line = preg_replace( '~⟦ref⟧(?:,\s*(?:or )?⟦ref⟧)+~', self::REFERENCE, $line );
			$lines[] = str_replace( self::REFERENCE, 'another message', $line );
		}
		return trim( html_entity_decode( strtr( implode( "\n", $lines ), $literals ), ENT_QUOTES | ENT_HTML5 ) );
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
