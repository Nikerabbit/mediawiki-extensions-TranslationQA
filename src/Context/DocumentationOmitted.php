<?php

namespace MediaWiki\Extension\TranslationQA\Context;

use RuntimeException;

/** An expected omission. The exception message is a fixed reason code. */
final class DocumentationOmitted extends RuntimeException {
}
