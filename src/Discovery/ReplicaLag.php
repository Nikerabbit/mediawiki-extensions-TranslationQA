<?php

namespace MediaWiki\Extension\TranslationQA\Discovery;

use RuntimeException;

/** Replica lag exceeds the discovery limit or cannot be measured. */
final class ReplicaLag extends RuntimeException {
}
