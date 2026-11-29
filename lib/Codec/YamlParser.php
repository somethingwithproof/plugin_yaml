<?php
/*
 * SPDX-FileCopyrightText: 2026 Thomas Vincent <thomasvincent@gmail.com>
 * SPDX-License-Identifier: GPL-2.0-or-later
 *
 * This file is part of plugin_yaml, a plugin for Cacti.
 * https://github.com/somethingwithproof/plugin_yaml
 *
 * This program is free software; you can redistribute it and/or modify it
 * under the terms of the GNU General Public License as published by the Free
 * Software Foundation; either version 2 of the License, or (at your option)
 * any later version.
 *
 * This program is distributed in the hope that it will be useful, but WITHOUT
 * ANY WARRANTY; without even the implied warranty of MERCHANTABILITY or
 * FITNESS FOR A PARTICULAR PURPOSE. See the GNU General Public License for
 * more details.
 */

declare(strict_types=1);

namespace Somethingwithproof\Yaml\Codec;

/**
 * Pure-PHP hardened YAML 1.2 safe-subset parser.
 *
 * Enforces strict document size, nesting depth, mapping key count, and alias
 * expansion limits to prevent resource exhaustion (including YAML billion-laughs
 * payloads) and rejects arbitrary executable/object tags.
 */
final class YamlParser {
	/**
	 * Maximum accepted YAML input size in bytes (4 MiB).
	 */
	public const MAX_BYTES = 4194304;

	/**
	 * Maximum permitted container nesting depth.
	 */
	public const MAX_DEPTH = 32;

	/**
	 * Maximum permitted mapping keys across a single document.
	 */
	public const MAX_KEYS = 50000;

	/**
	 * Maximum alias-expanded node multiplier relative to literal source nodes.
	 */
	public const MAX_ALIAS_EXPANSION_RATIO = 10;

	/**
	 * Absolute ceiling on total parsed/expanded nodes to cap memory usage.
	 */
	public const MAX_TOTAL_NODES = 100000;

	/**
	 * Safe YAML 1.2 core schema tags accepted by the parser.
	 *
	 * @var list<string>
	 */
	private const ALLOWED_TAGS = [
		'!!str',
		'!!int',
		'!!float',
		'!!bool',
		'!!null',
		'!!seq',
		'!!map',
		'tag:yaml.org,2002:str',
		'tag:yaml.org,2002:int',
		'tag:yaml.org,2002:float',
		'tag:yaml.org,2002:bool',
		'tag:yaml.org,2002:null',
		'tag:yaml.org,2002:seq',
		'tag:yaml.org,2002:map',
	];

	/**
	 * Preprocessed source lines stored as packed tuples: [lineNo, indent, text, raw].
	 *
	 * Packed 4-element lists avoid per-line string-keyed Zend HashTable allocations.
	 *
	 * @var list<array{0: int, 1: int, 2: string, 3: string}>
	 */
	private array $lines = [];

	/**
	 * Cached line count matching count($this->lines).
	 */
	private int $lineCount = 0;

	/**
	 * Whether the last preprocessed line was terminated by a line break.
	 */
	private bool $hasFinalNewline = false;

	/**
	 * Current cursor position in $this->lines.
	 */
	private int $pos = 0;

	/**
	 * Total mapping keys parsed so far in the current document.
	 */
	private int $keyCount = 0;

	/**
	 * Literal nodes parsed directly from source lines.
	 */
	private int $literalNodes = 0;

	/**
	 * Additional nodes created through alias dereferencing.
	 */
	private int $expandedNodes = 0;

	/**
	 * Anchored values keyed by anchor name.
	 *
	 * @var array<string, mixed>
	 */
	private array $anchors = [];

	/**
	 * Cached node count and relative nesting depth per anchor name to keep repeated alias dereferences O(1).
	 *
	 * @var array<string, array{nodes: int, depth: int}>
	 */
	private array $anchorStats = [];

	/**
	 * Maximum document bytes configured for this parser instance.
	 */
	private readonly int $maxBytes;

	/**
	 * Maximum nesting depth configured for this parser instance.
	 */
	private readonly int $maxDepth;

	/**
	 * Maximum mapping keys configured for this parser instance.
	 */
	private readonly int $maxKeys;

	/**
	 * Maximum alias expansion ratio configured for this parser instance.
	 */
	private readonly int $maxAliasExpansionRatio;

	/**
	 * Construct a hardened YAML 1.2 parser with optional custom limits.
	 *
	 * @param int $maxBytes Maximum input bytes.
	 * @param int $maxDepth Maximum container nesting depth.
	 * @param int $maxKeys Maximum mapping keys per document.
	 * @param int $maxAliasExpansionRatio Maximum expanded-to-literal node ratio.
	 */
	public function __construct(
		int $maxBytes = self::MAX_BYTES,
		int $maxDepth = self::MAX_DEPTH,
		int $maxKeys = self::MAX_KEYS,
		int $maxAliasExpansionRatio = self::MAX_ALIAS_EXPANSION_RATIO,
	) {
		$this->maxBytes               = $maxBytes;
		$this->maxDepth               = $maxDepth;
		$this->maxKeys                = $maxKeys;
		$this->maxAliasExpansionRatio = $maxAliasExpansionRatio;
	}

	/**
	 * Parse a YAML 1.2 string into native PHP arrays and scalars.
	 *
	 * @param string $input Raw YAML 1.2 document text.
	 * @return mixed Decoded PHP representation.
	 * @throws YamlException When syntax is invalid or security limits are exceeded.
	 */
	public static function parse(string $input): mixed {
		return (new self())->parseDocument($input);
	}

	/**
	 * Parse a YAML 1.2 string and assert that the root value is a mapping.
	 *
	 * @param string $input Raw YAML 1.2 document text.
	 * @return array<string, mixed> Decoded root mapping.
	 * @throws YamlException When parsing fails or the root is not a string-keyed mapping.
	 */
	public static function parseMap(string $input): array {
		$parsed = self::parse($input);

		if (!is_array($parsed) || ($parsed !== [] && array_is_list($parsed))) {
			throw new YamlException('YAML document root must be a mapping.');
		}

		$result = [];

		foreach ($parsed as $key => $value) {
			$result[(string) $key] = $value;
		}

		return $result;
	}

	/**
	 * Parse a YAML document using this parser's configured limits.
	 *
	 * @param string $input Raw YAML 1.2 document text.
	 * @return mixed Decoded PHP value.
	 * @throws YamlException When syntax or security constraints fail.
	 */
	public function parseDocument(string $input): mixed {
		if (strlen($input) > $this->maxBytes) {
			throw new YamlException(sprintf('YAML input exceeds maximum size of %d bytes.', $this->maxBytes));
		}

		if (str_contains($input, "\0")) {
			throw new YamlException('YAML input must not contain null bytes.');
		}

		// Strip optional UTF-8 BOM.
		if (str_starts_with($input, "\xEF\xBB\xBF")) {
			$input = substr($input, 3);
		}

		$this->lines           = [];
		$this->lineCount       = 0;
		$this->hasFinalNewline = false;
		$this->pos             = 0;
		$this->keyCount        = 0;
		$this->literalNodes    = 0;
		$this->expandedNodes   = 0;
		$this->anchors         = [];
		$this->anchorStats     = [];

		$normalized            = str_contains($input, "\r") ? str_replace(["\r\n", "\r"], "\n", $input) : $input;
		$this->hasFinalNewline = str_ends_with($normalized, "\n");
		$rawLines              = explode("\n", $this->hasFinalNewline ? substr($normalized, 0, -1) : $normalized);
		$inDoc                 = false;
		$hasContent            = false;
		$lines                 = [];

		foreach ($rawLines as $idx => $rawLine) {
			$lineNo = $idx + 1;
			$len    = strlen($rawLine);
			$indent = strspn($rawLine, ' ');

			if ($indent === $len) {
				$lines[] = [$lineNo, -1, '', $rawLine];

				continue;
			}

			$firstChar = $rawLine[$indent];

			if ($firstChar === '#') {
				$lines[] = [$lineNo, -1, '', $rawLine];

				continue;
			}

			if ($firstChar === "\t") {
				if (trim($rawLine) === '') {
					$lines[] = [$lineNo, -1, '', $rawLine];

					continue;
				}

				throw new YamlException(sprintf('Line %d: tabs are not allowed for YAML indentation.', $lineNo));
			}

			$text = $indent === 0 ? $rawLine : substr($rawLine, $indent);

			// Document markers and directives are only valid at column 0 in YAML 1.2;
			// indented occurrences (such as inside block scalars) remain literal content.
			if ($indent === 0) {
				if ($firstChar === '-' && ($text === '---' || str_starts_with($text, '--- ') || trim($text) === '---')) {
					if ($inDoc && $hasContent) {
						throw new YamlException(sprintf('Line %d: multi-document YAML streams are not permitted here.', $lineNo));
					}

					$inDoc   = true;
					$lines[] = [$lineNo, -1, '', $rawLine];

					continue;
				}

				if ($firstChar === '.' && ($text === '...' || str_starts_with($text, '... ') || trim($text) === '...')) {
					$this->hasFinalNewline = true;

					break;
				}

				if ($firstChar === '%' && (str_starts_with($text, '%YAML') || str_starts_with($text, '%TAG'))) {
					if (str_starts_with($text, '%TAG')) {
						throw new YamlException(sprintf('Line %d: custom %%TAG directives are disallowed in safe YAML mode.', $lineNo));
					}

					if ($hasContent) {
						throw new YamlException(sprintf('Line %d: %%YAML directive is not allowed after document content.', $lineNo));
					}

					$lines[] = [$lineNo, -1, '', $rawLine];

					continue;
				}
			}

			$inDoc      = true;
			$hasContent = true;
			$lines[]    = [$lineNo, $indent, $text, $rawLine];
		}

		$this->lines     = $lines;
		$this->lineCount = count($lines);

		$this->skipIgnorable();

		if ($this->pos >= $this->lineCount) {
			return [];
		}

		$first = $this->lines[$this->pos];
		$value = $this->parseNode($first[1], 0);
		$this->skipIgnorable();

		if ($this->pos < $this->lineCount) {
			$extra = $this->lines[$this->pos];

			throw new YamlException(sprintf('Line %d: unexpected trailing content "%s".', $extra[0], $extra[2]));
		}

		return $value;
	}

	/**
	 * Advance the cursor past blank and comment lines.
	 *
	 * @return void
	 */
	private function skipIgnorable(): void {
		$count = $this->lineCount;

		while ($this->pos < $count && $this->lines[$this->pos][1] < 0) {
			$this->pos++;
		}
	}

	/**
	 * Parse a block node starting at the current cursor.
	 *
	 * @param int $expectedIndent Expected indentation level of the node.
	 * @param int $depth Current nesting depth.
	 * @return mixed Decoded value.
	 * @throws YamlException On syntax or depth violations.
	 */
	private function parseNode(int $expectedIndent, int $depth): mixed {
		$this->assertDepth($depth);
		$this->skipIgnorable();

		if ($this->pos >= $this->lineCount) {
			return null;
		}

		$current = $this->lines[$this->pos];

		if ($current[1] < $expectedIndent) {
			return null;
		}

		$text = $current[2];

		if ($text === '-' || str_starts_with($text, '- ')) {
			return $this->parseSequence($current[1], $depth);
		}

		$cleanText = $this->stripInlineComment($text);

		if (str_starts_with($cleanText, '[') || str_starts_with($cleanText, '{')) {
			$this->pos++;

			return $this->parseInlineValue($cleanText, $current[0], $depth);
		}

		if ($this->findMappingColon($text) !== null) {
			return $this->parseMapping($current[1], $depth);
		}

		$this->pos++;

		return $this->parseInlineValue($cleanText, $current[0], $depth);
	}

	/**
	 * Parse a YAML block sequence at the given indentation.
	 *
	 * @param int $indent Indentation column of the '-' indicators.
	 * @param int $depth Current nesting depth.
	 * @return list<mixed> Decoded sequence.
	 * @throws YamlException On syntax or resource limit violations.
	 */
	private function parseSequence(int $indent, int $depth): array {
		$this->assertDepth($depth);
		$items = [];
		$count = $this->lineCount;

		while (true) {
			$this->skipIgnorable();

			if ($this->pos >= $count) {
				break;
			}

			$line = $this->lines[$this->pos];

			if ($line[1] < $indent) {
				break;
			}

			if ($line[1] > $indent) {
				throw new YamlException(sprintf('Line %d: invalid indentation inside sequence.', $line[0]));
			}

			$text = $line[2];

			if ($text !== '-' && !str_starts_with($text, '- ')) {
				break;
			}

			$this->recordLiteralNode();
			$rest   = $text === '-' ? '' : ltrim(substr($text, 2), ' ');
			$anchor = null;
			$tag    = null;
			$rest   = $this->extractPrefixTokens($rest, $line[0], $anchor, $tag);

			if ($rest === '' || $rest[0] === '#') {
				$this->pos++;
				$this->skipIgnorable();

				if ($this->pos < $count && $this->lines[$this->pos][1] > $indent) {
					$item = $this->parseNode($this->lines[$this->pos][1], $depth + 1);
				} else {
					$item = null;
				}
			} elseif ($this->isBlockScalarHeader($rest)) {
				$this->pos++;
				$item = $this->parseBlockScalar($rest, $indent, $line[0]);
			} elseif ($rest[0] !== '{' && $rest[0] !== '[' && $this->findMappingColon($rest) !== null) {
				// Inline mapping item after "- ", e.g. "- name: foo".
				$subIndent               = $indent + 2;
				$this->lines[$this->pos] = [$line[0], $subIndent, $rest, str_repeat(' ', $subIndent) . $rest];
				$item                    = $this->parseMapping($subIndent, $depth + 1);
			} else {
				$this->pos++;
				$item = $this->parseInlineValue($this->stripInlineComment($rest), $line[0], $depth + 1);
			}

			$item = $this->applyTag($item, $tag, $line[0]);

			if ($anchor !== null) {
				$this->anchors[$anchor] = $item;
				unset($this->anchorStats[$anchor]);
			}

			$items[] = $item;
		}

		return $items;
	}

	/**
	 * Parse a YAML block mapping at the given indentation.
	 *
	 * @param int $indent Indentation column of the mapping keys.
	 * @param int $depth Current nesting depth.
	 * @return array<string, mixed> Decoded mapping.
	 * @throws YamlException On syntax, key-limit, or merge violations.
	 */
	private function parseMapping(int $indent, int $depth): array {
		$this->assertDepth($depth);
		$map   = [];
		$count = $this->lineCount;

		while (true) {
			$this->skipIgnorable();

			if ($this->pos >= $count) {
				break;
			}

			$line = $this->lines[$this->pos];

			if ($line[1] < $indent) {
				break;
			}

			if ($line[1] > $indent) {
				throw new YamlException(sprintf('Line %d: unexpected indentation inside mapping.', $line[0]));
			}

			$text = $line[2];

			if ($text === '-' || str_starts_with($text, '- ')) {
				break;
			}

			$colonPos = $this->findMappingColon($text);

			if ($colonPos === null) {
				throw new YamlException(sprintf('Line %d: expected "key: value" mapping entry.', $line[0]));
			}

			$rawKey = trim(substr($text, 0, $colonPos));
			$rest   = ltrim(substr($text, $colonPos + 1), ' ');
			$key    = $this->parseMappingKey($rawKey, $line[0]);

			$this->keyCount++;

			if ($this->keyCount > $this->maxKeys) {
				throw new YamlException(sprintf('YAML document exceeds maximum mapping key limit of %d.', $this->maxKeys));
			}

			$this->recordLiteralNode();

			$anchor = null;
			$tag    = null;
			$rest   = $this->extractPrefixTokens($rest, $line[0], $anchor, $tag);

			if ($rest === '' || $rest[0] === '#') {
				$this->pos++;
				$this->skipIgnorable();

				if ($this->pos < $count) {
					$next = $this->lines[$this->pos];

					if ($next[1] > $indent) {
						$val = $this->parseNode($next[1], $depth + 1);
					} elseif ($next[1] === $indent && ($next[2] === '-' || str_starts_with($next[2], '- '))) {
						// YAML allows block sequence items at the same indent as the parent mapping key.
						$val = $this->parseSequence($indent, $depth + 1);
					} else {
						$val = null;
					}
				} else {
					$val = null;
				}
			} elseif ($this->isBlockScalarHeader($rest)) {
				$this->pos++;
				$val = $this->parseBlockScalar($rest, $indent, $line[0]);
			} else {
				$this->pos++;
				$val = $this->parseInlineValue($this->stripInlineComment($rest), $line[0], $depth + 1);
			}

			$val = $this->applyTag($val, $tag, $line[0]);

			if ($anchor !== null) {
				$this->anchors[$anchor] = $val;
				unset($this->anchorStats[$anchor]);
			}

			if ($rawKey === '<<') {
				$map = $this->applyMergeKey($map, $val, $line[0]);
			} else {
				$map[$key] = $val;
			}
		}

		return $map;
	}

	/**
	 * Apply a YAML merge key (<<) onto the current mapping without overriding explicit keys.
	 *
	 * @param array<string, mixed> $map Current mapping accumulator.
	 * @param mixed $val Value referenced by the merge key.
	 * @param int $lineNo Source line number for error reporting.
	 * @return array<string, mixed> Merged mapping.
	 * @throws YamlException When the merge source is not a mapping or list of mappings.
	 */
	private function applyMergeKey(array $map, mixed $val, int $lineNo): array {
		$sources = [];

		if (is_array($val) && array_is_list($val)) {
			foreach ($val as $entry) {
				if (!is_array($entry) || ($entry !== [] && array_is_list($entry))) {
					throw new YamlException(sprintf('Line %d: merge key "<<" sequence must contain only mappings.', $lineNo));
				}

				$sources[] = $entry;
			}
		} elseif (is_array($val)) {
			$sources[] = $val;
		} else {
			throw new YamlException(sprintf('Line %d: merge key "<<" requires a mapping or sequence of mappings.', $lineNo));
		}

		foreach ($sources as $src) {
			foreach ($src as $k => $v) {
				$kStr = (string) $k;

				if (!array_key_exists($kStr, $map)) {
					$map[$kStr] = $v;
				}
			}
		}

		return $map;
	}

	/**
	 * Parse a YAML literal (|) or folded (>) block scalar.
	 *
	 * @param string $header Block scalar indicator header (e.g. "|", "|-", ">+").
	 * @param int $parentIndent Indentation of the owning key or sequence item.
	 * @param int $lineNo Source line number of the header.
	 * @return string Decoded multiline string.
	 * @throws YamlException On invalid header syntax.
	 */
	private function parseBlockScalar(string $header, int $parentIndent, int $lineNo): string {
		$cleanHeader = trim($this->stripInlineComment($header));

		if (preg_match('/^([|>])([+-])?([1-9])?$/D', $cleanHeader, $matches) !== 1) {
			throw new YamlException(sprintf('Line %d: invalid block scalar header "%s".', $lineNo, $cleanHeader));
		}

		$style       = $matches[1];
		$chomping    = $matches[2] ?? '';
		$explicit    = isset($matches[3]) ? (int) $matches[3] : null;
		$blockIndent = $explicit !== null ? $parentIndent + $explicit : null;

		$collected = [];
		$count     = $this->lineCount;

		while ($this->pos < $count) {
			$raw = $this->lines[$this->pos][3];

			if (trim($raw) === '') {
				$collected[] = '';
				$this->pos++;

				continue;
			}

			$lineIndent = strspn($raw, ' ');

			if ($lineIndent <= $parentIndent) {
				break;
			}

			if ($blockIndent === null) {
				$blockIndent = $lineIndent;
			}

			if ($lineIndent < $blockIndent) {
				break;
			}

			$collected[] = substr($raw, $blockIndent);
			$this->pos++;
		}

		$terminated    = ($this->pos < $count) || $this->hasFinalNewline;
		$trailingEmpty = 0;

		while ($collected !== [] && $collected[count($collected) - 1] === '') {
			array_pop($collected);
			$trailingEmpty++;
		}

		if ($style === '|') {
			$result = implode("\n", $collected);
		} else {
			$result = $this->foldLines($collected);
		}

		if ($chomping === '-') {
			return $result;
		}

		if ($chomping === '+') {
			if ($trailingEmpty > 0) {
				$trailingNewlines = $terminated ? $trailingEmpty : ($trailingEmpty - 1);

				return $result . ($collected !== [] ? "\n" : '') . str_repeat("\n", $trailingNewlines);
			}

			return $result . ($collected !== [] && $terminated ? "\n" : '');
		}

		return $result === '' ? '' : (($terminated || $trailingEmpty > 0) ? $result . "\n" : $result);
	}

	/**
	 * Fold non-empty lines according to YAML folded block scalar (>) rules.
	 *
	 * @param list<string> $lines Stripped content lines.
	 * @return string Folded text.
	 */
	private function foldLines(array $lines): string {
		$out   = '';
		$count = count($lines);

		for ($i = 0; $i < $count; $i++) {
			$cur = $lines[$i];

			if ($i === 0) {
				$out .= $cur;

				continue;
			}

			$prev = $lines[$i - 1];

			if ($cur === '') {
				$out .= "\n";
			} elseif ($prev === '') {
				$out .= $cur;
			} elseif (str_starts_with($cur, ' ') || str_starts_with($prev, ' ')) {
				$out .= "\n" . $cur;
			} else {
				$out .= ' ' . $cur;
			}
		}

		return $out;
	}

	/**
	 * Parse an inline scalar, alias, flow sequence, or flow mapping.
	 *
	 * @param string $value Trimmed inline YAML expression.
	 * @param int $lineNo Source line number.
	 * @param int $depth Current nesting depth.
	 * @return mixed Decoded value.
	 * @throws YamlException On invalid syntax, forbidden tags, or alias DoS violations.
	 */
	private function parseInlineValue(string $value, int $lineNo, int $depth): mixed {
		$this->assertDepth($depth);
		$trimmed = trim($value);

		if ($trimmed === '') {
			return null;
		}

		$anchor  = null;
		$tag     = null;
		$trimmed = $this->extractPrefixTokens($trimmed, $lineNo, $anchor, $tag);

		if ($trimmed === '') {
			$result = null;
		} elseif (str_starts_with($trimmed, '*')) {
			$result = $this->resolveAlias(substr($trimmed, 1), $lineNo, $depth);
		} elseif (str_starts_with($trimmed, '[')) {
			$result = $this->parseFlowSequence($trimmed, $lineNo, $depth);
		} elseif (str_starts_with($trimmed, '{')) {
			$result = $this->parseFlowMapping($trimmed, $lineNo, $depth);
		} elseif (str_starts_with($trimmed, '"')) {
			$result = $this->parseDoubleQuoted($trimmed, $lineNo);
		} elseif (str_starts_with($trimmed, "'")) {
			$result = $this->parseSingleQuoted($trimmed, $lineNo);
		} else {
			$result = $this->parsePlainScalar($trimmed);
		}

		$result = $this->applyTag($result, $tag, $lineNo);

		if ($anchor !== null) {
			$this->anchors[$anchor] = $result;
			unset($this->anchorStats[$anchor]);
		}

		return $result;
	}

	/**
	 * Parse a YAML flow sequence (`[a, b, c]`).
	 *
	 * @param string $text Raw flow sequence string.
	 * @param int $lineNo Source line number.
	 * @param int $depth Current nesting depth.
	 * @return list<mixed> Decoded sequence.
	 * @throws YamlException On malformed brackets or depth violations.
	 */
	private function parseFlowSequence(string $text, int $lineNo, int $depth): array {
		$this->assertDepth($depth);

		if (!str_ends_with($text, ']')) {
			throw new YamlException(sprintf('Line %d: unterminated flow sequence.', $lineNo));
		}

		$inner = trim(substr($text, 1, -1));

		if ($inner === '') {
			return [];
		}

		$parts = $this->splitFlowItems($inner, $lineNo);
		$items = [];

		foreach ($parts as $part) {
			$this->recordLiteralNode();
			$items[] = $this->parseInlineValue($part, $lineNo, $depth + 1);
		}

		return $items;
	}

	/**
	 * Parse a YAML flow mapping (`{a: 1, b: 2}`).
	 *
	 * @param string $text Raw flow mapping string.
	 * @param int $lineNo Source line number.
	 * @param int $depth Current nesting depth.
	 * @return array<string, mixed> Decoded mapping.
	 * @throws YamlException On malformed braces, key limit, or syntax errors.
	 */
	private function parseFlowMapping(string $text, int $lineNo, int $depth): array {
		$this->assertDepth($depth);

		if (!str_ends_with($text, '}')) {
			throw new YamlException(sprintf('Line %d: unterminated flow mapping.', $lineNo));
		}

		$inner = trim(substr($text, 1, -1));

		if ($inner === '') {
			return [];
		}

		$parts = $this->splitFlowItems($inner, $lineNo);
		$map   = [];

		foreach ($parts as $part) {
			$colon = $this->findMappingColon($part);

			if ($colon === null) {
				throw new YamlException(sprintf('Line %d: invalid flow mapping entry "%s".', $lineNo, $part));
			}

			$this->keyCount++;

			if ($this->keyCount > $this->maxKeys) {
				throw new YamlException(sprintf('YAML document exceeds maximum mapping key limit of %d.', $this->maxKeys));
			}

			$this->recordLiteralNode();
			$rawKey = trim(substr($part, 0, $colon));
			$key    = $this->parseMappingKey($rawKey, $lineNo);
			$val    = $this->parseInlineValue(trim(substr($part, $colon + 1)), $lineNo, $depth + 1);

			if ($rawKey === '<<') {
				$map = $this->applyMergeKey($map, $val, $lineNo);
			} else {
				$map[$key] = $val;
			}
		}

		return $map;
	}

	/**
	 * Split a flow container's top-level comma-separated elements while respecting
	 * nested brackets, braces, and quoted strings.
	 *
	 * @param string $inner Inner flow text excluding outer delimiters.
	 * @param int $lineNo Source line number.
	 * @return list<string> Individual item strings.
	 * @throws YamlException On unbalanced quotes or delimiters.
	 */
	private function splitFlowItems(string $inner, int $lineNo): array {
		$items          = [];
		$start          = 0;
		$len            = strlen($inner);
		$inSingle       = false;
		$inDouble       = false;
		$expectingToken = true;
		$inPrefix       = false;
		$brackets       = 0;
		$braces         = 0;

		for ($i = 0; $i < $len; $i++) {
			$ch = $inner[$i];

			if ($inSingle) {
				if ($ch === "'") {
					if ($i + 1 < $len && $inner[$i + 1] === "'") {
						$i++;
					} else {
						$inSingle = false;
					}
				}

				continue;
			}

			if ($inDouble) {
				if ($ch === '\\' && $i + 1 < $len) {
					$i++;
				} elseif ($ch === '"') {
					$inDouble = false;
				}

				continue;
			}

			if ($inPrefix) {
				if ($ch === ' ' || $ch === "\t") {
					$inPrefix       = false;
					$expectingToken = true;
				}

				continue;
			}

			if ($expectingToken) {
				if ($ch === ' ' || $ch === "\t") {
					continue;
				}

				if ($ch === "'") {
					$inSingle       = true;
					$expectingToken = false;

					continue;
				}

				if ($ch === '"') {
					$inDouble       = true;
					$expectingToken = false;

					continue;
				}

				if ($ch === '&' || $ch === '!') {
					$inPrefix       = true;
					$expectingToken = false;

					continue;
				}
			}

			if ($ch === '[') {
				$brackets++;
				$expectingToken = true;
			} elseif ($ch === ']') {
				$brackets--;
				$expectingToken = false;
			} elseif ($ch === '{') {
				$braces++;
				$expectingToken = true;
			} elseif ($ch === '}') {
				$braces--;
				$expectingToken = false;
			} elseif ($ch === ',' && $brackets === 0 && $braces === 0) {
				$trimmed = trim(substr($inner, $start, $i - $start));

				if ($trimmed !== '') {
					$items[] = $trimmed;
				}

				$start          = $i + 1;
				$expectingToken = true;
			} elseif ($ch === ',') {
				$expectingToken = true;
			} elseif ($ch === ':' && ($i + 1 === $len || $inner[$i + 1] === ' ' || $inner[$i + 1] === "\t" || $inner[$i + 1] === '"' || $inner[$i + 1] === "'" || $inner[$i + 1] === '[' || $inner[$i + 1] === '{')) {
				$expectingToken = true;
			} else {
				$expectingToken = false;
			}
		}

		if ($inSingle || $inDouble || $brackets !== 0 || $braces !== 0) {
			throw new YamlException(sprintf('Line %d: unbalanced quotes or delimiters in flow collection.', $lineNo));
		}

		$trimmed = trim(substr($inner, $start));

		if ($trimmed !== '') {
			$items[] = $trimmed;
		}

		return $items;
	}

	/**
	 * Extract leading anchor (&name) and tag (!tag / !!type) prefixes from a node value.
	 *
	 * @param string $text Raw value text.
	 * @param int $lineNo Source line number.
	 * @param ?string $anchor Populated anchor identifier if present.
	 * @param ?string $tag Populated safe YAML tag if present.
	 * @return string Remaining value expression after prefixes.
	 * @throws YamlException When an executable or non-safe YAML tag is encountered.
	 */
	private function extractPrefixTokens(string $text, int $lineNo, ?string &$anchor, ?string &$tag): string {
		if ($text === '') {
			return '';
		}

		$first = $text[0];

		if ($first !== ' ' && $first !== '!' && $first !== '&') {
			return $text;
		}

		$remaining = $first === ' ' ? ltrim($text, ' ') : $text;

		while ($remaining !== '') {
			$lead = $remaining[0];

			if ($lead === '!') {
				$space = strpos($remaining, ' ');
				$tok   = $space === false ? $remaining : substr($remaining, 0, $space);

				if (!in_array($tok, self::ALLOWED_TAGS, true)) {
					throw new YamlException(sprintf('Line %d: disallowed YAML tag "%s" rejected for security.', $lineNo, $tok));
				}

				$tag       = $tok;
				$remaining = $space === false ? '' : ltrim(substr($remaining, $space + 1), ' ');

				continue;
			}

			if ($lead === '&') {
				$space = strpos($remaining, ' ');
				$tok   = $space === false ? $remaining : substr($remaining, 0, $space);
				$name  = substr($tok, 1);

				if (preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $name) !== 1) {
					throw new YamlException(sprintf('Line %d: invalid YAML anchor name "%s".', $lineNo, $name));
				}

				$anchor    = $name;
				$remaining = $space === false ? '' : ltrim(substr($remaining, $space + 1), ' ');

				continue;
			}

			break;
		}

		return $remaining;
	}

	/**
	 * Resolve a YAML alias (*name) while enforcing billion-laughs expansion and depth ceilings.
	 *
	 * @param string $name Anchor name referenced by alias.
	 * @param int $lineNo Source line number.
	 * @param int $depth Current nesting depth at the alias use site.
	 * @return mixed Cloned value from the anchor table.
	 * @throws YamlException When the alias is unknown or exceeds depth or expansion budgets.
	 */
	private function resolveAlias(string $name, int $lineNo, int $depth): mixed {
		$this->assertDepth($depth);
		$name = trim($name);

		if (!array_key_exists($name, $this->anchors)) {
			throw new YamlException(sprintf('Line %d: undefined YAML alias "*%s".', $lineNo, $name));
		}

		$value = $this->anchors[$name];
		$stats = $this->anchorStats[$name] ??= $this->measureValue($value, 0);
		$this->assertDepth($depth + $stats['depth']);
		$this->expandedNodes += $stats['nodes'];

		$totalNodes = $this->literalNodes + $this->expandedNodes;
		$baseline   = max(1, $this->literalNodes);

		if ($totalNodes > self::MAX_TOTAL_NODES || ($this->expandedNodes > 50 && $this->expandedNodes > $baseline * $this->maxAliasExpansionRatio)) {
			throw new YamlException(sprintf('Line %d: YAML alias expansion limit exceeded (possible billion-laughs payload).', $lineNo));
		}

		return $value;
	}

	/**
	 * Measure total node count and relative nesting depth inside an anchored value.
	 *
	 * @param mixed $value Anchored scalar or container.
	 * @param int $depth Current recursion depth relative to the anchor root.
	 * @return array{nodes: int, depth: int} Node count and relative nesting depth.
	 * @throws YamlException When expanded structure exceeds maximum depth or node ceiling.
	 */
	private function measureValue(mixed $value, int $depth): array {
		$this->assertDepth($depth);

		if (!is_array($value) || $value === []) {
			return ['nodes' => 1, 'depth' => 0];
		}

		$count         = 1;
		$maxChildDepth = 0;

		foreach ($value as $child) {
			$childStats = $this->measureValue($child, $depth + 1);
			$count += $childStats['nodes'];

			if ($count > self::MAX_TOTAL_NODES) {
				throw new YamlException('YAML alias expansion exceeded maximum node count.');
			}

			$childDepth = $childStats['depth'] + 1;

			if ($childDepth > $maxChildDepth) {
				$maxChildDepth = $childDepth;
			}
		}

		return ['nodes' => $count, 'depth' => $maxChildDepth];
	}

	/**
	 * Apply an allowlisted YAML 1.2 core tag conversion to a decoded value.
	 *
	 * @param mixed $value Decoded value.
	 * @param ?string $tag Optional core YAML tag.
	 * @param int $lineNo Source line number.
	 * @return mixed Converted value.
	 * @throws YamlException When value cannot satisfy the explicit tag.
	 */
	private function applyTag(mixed $value, ?string $tag, int $lineNo): mixed {
		if ($tag === null) {
			return $value;
		}

		$short = str_starts_with($tag, 'tag:yaml.org,2002:') ? '!!' . substr($tag, 18) : $tag;

		return match ($short) {
			'!!str'   => is_scalar($value) ? (string) $value : ($value === null ? '' : throw new YamlException(sprintf('Line %d: cannot coerce non-scalar to !!str.', $lineNo))),
			'!!int'   => is_int($value) ? $value : (is_scalar($value) && is_numeric((string) $value) ? (int) $value : throw new YamlException(sprintf('Line %d: invalid !!int value.', $lineNo))),
			'!!float' => is_float($value) || is_int($value) ? (float) $value : (is_scalar($value) && is_numeric((string) $value) ? (float) $value : throw new YamlException(sprintf('Line %d: invalid !!float value.', $lineNo))),
			'!!bool'  => $this->coerceBoolTag($value, $lineNo),
			'!!null'  => null,
			'!!seq'   => is_array($value) && array_is_list($value) ? $value : throw new YamlException(sprintf('Line %d: !!seq requires a sequence.', $lineNo)),
			'!!map'   => is_array($value) && ($value === [] || !array_is_list($value)) ? $value : throw new YamlException(sprintf('Line %d: !!map requires a mapping.', $lineNo)),
			default   => throw new YamlException(sprintf('Line %d: disallowed YAML tag "%s".', $lineNo, $tag)),
		};
	}

	/**
	 * Coerce an explicit `!!bool` tagged value while rejecting unrecognized spellings.
	 *
	 * @param mixed $value Decoded value before tag application.
	 * @param int $lineNo Source line number.
	 * @return bool Validated boolean value.
	 * @throws YamlException When the value is not a recognized boolean spelling.
	 */
	private function coerceBoolTag(mixed $value, int $lineNo): bool {
		if (is_bool($value)) {
			return $value;
		}

		if (is_int($value)) {
			if ($value === 1) {
				return true;
			}

			if ($value === 0) {
				return false;
			}

			throw new YamlException(sprintf('Line %d: invalid !!bool value.', $lineNo));
		}

		if (is_string($value)) {
			$lower = strtolower(trim($value));

			if ($lower === 'true' || $lower === '1') {
				return true;
			}

			if ($lower === 'false' || $lower === '0') {
				return false;
			}
		}

		throw new YamlException(sprintf('Line %d: invalid !!bool value.', $lineNo));
	}

	/**
	 * Parse a mapping key (quoted or plain) into a string.
	 *
	 * @param string $rawKey Raw key token before ':'.
	 * @param int $lineNo Source line number.
	 * @return string Decoded key string.
	 * @throws YamlException On invalid quoted key syntax.
	 */
	private function parseMappingKey(string $rawKey, int $lineNo): string {
		if ($rawKey === '') {
			throw new YamlException(sprintf('Line %d: empty YAML mapping key.', $lineNo));
		}

		if (str_starts_with($rawKey, '"')) {
			return $this->parseDoubleQuoted($rawKey, $lineNo);
		}

		if (str_starts_with($rawKey, "'")) {
			return $this->parseSingleQuoted($rawKey, $lineNo);
		}

		return $rawKey;
	}

	/**
	 * Parse a double-quoted YAML scalar with standard YAML 1.2 escapes.
	 *
	 * @param string $text Raw double-quoted token.
	 * @param int $lineNo Source line number.
	 * @return string Unescaped string.
	 * @throws YamlException When quotes are unterminated or escape sequences are invalid.
	 */
	private function parseDoubleQuoted(string $text, int $lineNo): string {
		if (strlen($text) < 2 || !str_ends_with($text, '"')) {
			throw new YamlException(sprintf('Line %d: unterminated double-quoted string.', $lineNo));
		}

		$inner = substr($text, 1, -1);

		if (!str_contains($inner, '\\')) {
			if (str_contains($inner, '"')) {
				throw new YamlException(sprintf('Line %d: unexpected content after closing double quote.', $lineNo));
			}

			return $inner;
		}

		$len = strlen($inner);
		$out = '';
		$i   = 0;

		while ($i < $len) {
			$slash = strpos($inner, '\\', $i);

			if ($slash === false) {
				$tail = substr($inner, $i);

				if (str_contains($tail, '"')) {
					throw new YamlException(sprintf('Line %d: unexpected content after closing double quote.', $lineNo));
				}

				$out .= $tail;

				break;
			}

			if ($slash > $i) {
				$chunk = substr($inner, $i, $slash - $i);

				if (str_contains($chunk, '"')) {
					throw new YamlException(sprintf('Line %d: unexpected content after closing double quote.', $lineNo));
				}

				$out .= $chunk;
			}

			if ($slash + 1 >= $len) {
				throw new YamlException(sprintf('Line %d: dangling escape in double-quoted string.', $lineNo));
			}

			$i    = $slash + 1;
			$next = $inner[$i];
			$out .= match ($next) {
				'n'     => "\n",
				'r'     => "\r",
				't'     => "\t",
				'"'     => '"',
				'\\'    => '\\',
				'/'     => '/',
				' '     => ' ',
				'0'     => throw new YamlException(sprintf('Line %d: null byte escape is disallowed.', $lineNo)),
				'x'     => $this->decodeHexEscape($inner, $i, 2, $lineNo),
				'u'     => $this->decodeHexEscape($inner, $i, 4, $lineNo),
				default => throw new YamlException(sprintf('Line %d: unsupported escape sequence "\\%s".', $lineNo, $next)),
			};
			$i++;
		}

		return $out;
	}

	/**
	 * Decode a fixed-width hex or Unicode escape sequence inside a double-quoted string.
	 *
	 * @param string $inner Inner string contents.
	 * @param int $index Current cursor index (advanced past hex digits).
	 * @param int $digits Number of hex digits to consume (2 or 4).
	 * @param int $lineNo Source line number.
	 * @return string UTF-8 encoded character.
	 * @throws YamlException On invalid hex digits, surrogates, or null code points.
	 */
	private function decodeHexEscape(string $inner, int &$index, int $digits, int $lineNo): string {
		$hex = substr($inner, $index + 1, $digits);

		if (strlen($hex) !== $digits || preg_match('/^[0-9a-fA-F]+$/D', $hex) !== 1) {
			throw new YamlException(sprintf('Line %d: invalid hex escape sequence.', $lineNo));
		}

		$code = (int) hexdec($hex);

		if ($code === 0) {
			throw new YamlException(sprintf('Line %d: null code point escape is disallowed.', $lineNo));
		}

		$index += $digits;

		return $this->encodeUtf8CodePoint($code, $lineNo);
	}

	/**
	 * Encode a Unicode scalar value to UTF-8 without requiring ext-mbstring.
	 *
	 * @param int $code Unicode code point.
	 * @param int $lineNo Source line number.
	 * @return string UTF-8 byte sequence.
	 * @throws YamlException When the code point is NUL, a UTF-16 surrogate, or out of range.
	 */
	private function encodeUtf8CodePoint(int $code, int $lineNo): string {
		if ($code <= 0 || ($code >= 0xD800 && $code <= 0xDFFF) || $code > 0x10FFFF) {
			throw new YamlException(sprintf('Line %d: invalid Unicode code point U+%04X.', $lineNo, $code));
		}

		if ($code <= 0x7F) {
			return chr($code);
		}

		if ($code <= 0x7FF) {
			return chr(0xC0 | ($code >> 6)) . chr(0x80 | ($code & 0x3F));
		}

		if ($code <= 0xFFFF) {
			return chr(0xE0 | ($code >> 12))
				. chr(0x80 | (($code >> 6) & 0x3F))
				. chr(0x80 | ($code & 0x3F));
		}

		return chr(0xF0 | ($code >> 18))
			. chr(0x80 | (($code >> 12) & 0x3F))
			. chr(0x80 | (($code >> 6) & 0x3F))
			. chr(0x80 | ($code & 0x3F));
	}

	/**
	 * Parse a single-quoted YAML scalar where doubled single quotes escape a literal quote.
	 *
	 * @param string $text Raw single-quoted token.
	 * @param int $lineNo Source line number.
	 * @return string Decoded string.
	 * @throws YamlException When quotes are unterminated or trailing content follows the closing quote.
	 */
	private function parseSingleQuoted(string $text, int $lineNo): string {
		if (strlen($text) < 2 || !str_ends_with($text, "'")) {
			throw new YamlException(sprintf('Line %d: unterminated single-quoted string.', $lineNo));
		}

		$inner = substr($text, 1, -1);

		if (!str_contains($inner, "'")) {
			return $inner;
		}

		$len = strlen($inner);
		$out = '';
		$pos = 0;

		while ($pos < $len) {
			$quote = strpos($inner, "'", $pos);

			if ($quote === false) {
				$out .= substr($inner, $pos);

				break;
			}

			if ($quote + 1 >= $len || $inner[$quote + 1] !== "'") {
				throw new YamlException(sprintf('Line %d: unexpected content after closing single quote.', $lineNo));
			}

			$out .= substr($inner, $pos, $quote - $pos) . "'";
			$pos = $quote + 2;
		}

		return $out;
	}

	/**
	 * Parse an unquoted YAML 1.2 Core Schema scalar.
	 *
	 * @param string $text Trimmed unquoted token.
	 * @return mixed Decoded scalar (null, bool, int, float, or string).
	 */
	private function parsePlainScalar(string $text): mixed {
		if ($text === '') {
			return '';
		}

		$first = $text[0];

		if ($first === '~' || $first === 'n' || $first === 'N') {
			if ($text === '~' || $text === 'null' || $text === 'Null' || $text === 'NULL') {
				return null;
			}

			return $text;
		}

		if ($first === 't' || $first === 'T') {
			if ($text === 'true' || $text === 'True' || $text === 'TRUE') {
				return true;
			}

			return $text;
		}

		if ($first === 'f' || $first === 'F') {
			if ($text === 'false' || $text === 'False' || $text === 'FALSE') {
				return false;
			}

			return $text;
		}

		if (($first >= '0' && $first <= '9') || $first === '+' || $first === '-' || $first === '.') {
			if ($first === '.' || (($first === '+' || $first === '-') && strlen($text) >= 2 && $text[1] === '.')) {
				if ($text === '.nan' || $text === '.NaN' || $text === '.NAN') {
					return NAN;
				}

				if (
					$text === '.inf'
					|| $text === '.Inf'
					|| $text === '.INF'
					|| $text === '+.inf'
					|| $text === '+.Inf'
					|| $text === '+.INF'
				) {
					return INF;
				}

				if ($text === '-.inf' || $text === '-.Inf' || $text === '-.INF') {
					return -INF;
				}
			}

			if (preg_match('/^[+-]?(?:0|[1-9][0-9]*)$/D', $text) === 1) {
				return (int) $text;
			}

			if ($first === '0') {
				if (preg_match('/^0x[0-9a-fA-F]+$/D', $text) === 1) {
					return (int) hexdec(substr($text, 2));
				}

				if (preg_match('/^0o[0-7]+$/D', $text) === 1) {
					return (int) octdec(substr($text, 2));
				}
			}

			if (preg_match('/^[+-]?(?:[0-9]+\.[0-9]*|\.[0-9]+)(?:[eE][+-]?[0-9]+)?$/D', $text) === 1) {
				return (float) $text;
			}
		}

		return $text;
	}

	/**
	 * Locate the mapping key/value delimiter colon outside quotes and flow brackets.
	 *
	 * Uses a C-level strcspn() fast path for plain unquoted keys before falling
	 * back to full quote/bracket-aware scanning.
	 *
	 * @param string $text Trimmed YAML line text.
	 * @return ?int Byte offset of the colon, or null if not a mapping entry.
	 */
	private function findMappingColon(string $text): ?int {
		$len = strlen($text);

		if ($len === 0) {
			return null;
		}

		$fastPos = strcspn($text, "':\"[]{}#");

		if ($fastPos === $len) {
			return null;
		}

		$hit = $text[$fastPos];

		if ($hit === ':' && ($fastPos + 1 === $len || $text[$fastPos + 1] === ' ')) {
			return $fastPos;
		}

		if ($hit === '#' && ($fastPos === 0 || $text[$fastPos - 1] === ' ')) {
			return null;
		}

		$inSingle       = false;
		$inDouble       = false;
		$expectingToken = $fastPos === 0;
		$inPrefix       = false;
		$brackets       = 0;
		$braces         = 0;

		for ($i = $fastPos; $i < $len; $i++) {
			$ch = $text[$i];

			if ($inSingle) {
				if ($ch === "'") {
					if ($i + 1 < $len && $text[$i + 1] === "'") {
						$i++;
					} else {
						$inSingle = false;
					}
				}

				continue;
			}

			if ($inDouble) {
				if ($ch === '\\' && $i + 1 < $len) {
					$i++;
				} elseif ($ch === '"') {
					$inDouble = false;
				}

				continue;
			}

			if ($inPrefix) {
				if ($ch === ' ' || $ch === "\t") {
					$inPrefix       = false;
					$expectingToken = true;
				}

				continue;
			}

			if ($expectingToken) {
				if ($ch === ' ' || $ch === "\t") {
					continue;
				}

				if ($ch === "'") {
					$inSingle       = true;
					$expectingToken = false;

					continue;
				}

				if ($ch === '"') {
					$inDouble       = true;
					$expectingToken = false;

					continue;
				}

				if ($ch === '&' || $ch === '!') {
					$inPrefix       = true;
					$expectingToken = false;

					continue;
				}
			}

			if ($ch === '[') {
				$brackets++;
				$expectingToken = true;
			} elseif ($ch === ']') {
				$brackets--;
				$expectingToken = false;
			} elseif ($ch === '{') {
				$braces++;
				$expectingToken = true;
			} elseif ($ch === '}') {
				$braces--;
				$expectingToken = false;
			} elseif ($ch === ',') {
				$expectingToken = true;
			} elseif ($ch === '#' && ($i === 0 || $text[$i - 1] === ' ')) {
				return null;
			} elseif ($ch === ':' && $brackets === 0 && $braces === 0) {
				if ($i + 1 === $len || $text[$i + 1] === ' ') {
					return $i;
				}

				$expectingToken = false;
			} elseif ($ch === ':' && ($i + 1 === $len || $text[$i + 1] === ' ' || $text[$i + 1] === "\t" || $text[$i + 1] === '"' || $text[$i + 1] === "'" || $text[$i + 1] === '[' || $text[$i + 1] === '{')) {
				$expectingToken = true;
			} else {
				$expectingToken = false;
			}
		}

		return null;
	}

	/**
	 * Remove a trailing YAML comment while preserving '#' inside quotes.
	 *
	 * @param string $text Raw value text.
	 * @return string Text without trailing comments.
	 */
	private function stripInlineComment(string $text): string {
		if (!str_contains($text, '#')) {
			return rtrim($text);
		}

		$len            = strlen($text);
		$inSingle       = false;
		$inDouble       = false;
		$expectingToken = true;
		$inPrefix       = false;

		for ($i = 0; $i < $len; $i++) {
			$ch = $text[$i];

			if ($inSingle) {
				if ($ch === "'") {
					if ($i + 1 < $len && $text[$i + 1] === "'") {
						$i++;
					} else {
						$inSingle = false;
					}
				}

				continue;
			}

			if ($inDouble) {
				if ($ch === '\\' && $i + 1 < $len) {
					$i++;
				} elseif ($ch === '"') {
					$inDouble = false;
				}

				continue;
			}

			if ($inPrefix) {
				if ($ch === ' ' || $ch === "\t") {
					$inPrefix       = false;
					$expectingToken = true;
				}

				continue;
			}

			if ($expectingToken) {
				if ($ch === ' ' || $ch === "\t") {
					continue;
				}

				if ($ch === "'") {
					$inSingle       = true;
					$expectingToken = false;

					continue;
				}

				if ($ch === '"') {
					$inDouble       = true;
					$expectingToken = false;

					continue;
				}

				if ($ch === '&' || $ch === '!') {
					$inPrefix       = true;
					$expectingToken = false;

					continue;
				}
			}

			if ($ch === '#' && ($i === 0 || $text[$i - 1] === ' ')) {
				return rtrim(substr($text, 0, $i));
			}

			if ($ch === '[' || $ch === '{' || $ch === ',') {
				$expectingToken = true;
			} elseif ($ch === ':' && ($i + 1 === $len || $text[$i + 1] === ' ' || $text[$i + 1] === "\t" || $text[$i + 1] === '"' || $text[$i + 1] === "'" || $text[$i + 1] === '[' || $text[$i + 1] === '{')) {
				$expectingToken = true;
			} else {
				$expectingToken = false;
			}
		}

		return rtrim($text);
	}

	/**
	 * Check whether an expression starts a YAML block scalar header.
	 *
	 * @param string $text Trimmed value expression.
	 * @return bool
	 */
	private function isBlockScalarHeader(string $text): bool {
		if ($text === '' || ($text[0] !== '|' && $text[0] !== '>')) {
			return false;
		}

		$clean = trim($this->stripInlineComment($text));

		return preg_match('/^[|>][+-]?[1-9]?$/D', $clean) === 1;
	}

	/**
	 * Assert that the current nesting depth does not exceed $this->maxDepth.
	 *
	 * @param int $depth Current depth.
	 * @return void
	 * @throws YamlException When depth exceeds the configured ceiling.
	 */
	private function assertDepth(int $depth): void {
		if ($depth > $this->maxDepth) {
			throw new YamlException(sprintf('YAML nesting depth exceeds maximum limit of %d.', $this->maxDepth));
		}
	}

	/**
	 * Increment literal node counter and enforce global node ceiling.
	 *
	 * @return void
	 * @throws YamlException When total nodes exceed MAX_TOTAL_NODES.
	 */
	private function recordLiteralNode(): void {
		$this->literalNodes++;

		if (($this->literalNodes + $this->expandedNodes) > self::MAX_TOTAL_NODES) {
			throw new YamlException('YAML document exceeded maximum node budget.');
		}
	}
}
