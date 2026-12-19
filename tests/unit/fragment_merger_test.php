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

namespace Somethingwithproof\Yaml\Tests\Unit;

use Somethingwithproof\Yaml\Codec\YamlException;
use Somethingwithproof\Yaml\Merge\FragmentMerger;
use Somethingwithproof\Yaml\Merge\MergePolicy;
use Somethingwithproof\Yaml\Merge\PlaceholderParser;

/**
 * Unit tests for JCasC-style multi-file fragment merging, list merge modes,
 * strict conflict detection, and placeholder inspection.
 */

it('directory merge by key and strict vs overlay', function () {
		$dir = sys_get_temp_dir() . '/plugin_yaml_merge_' . bin2hex(random_bytes(4));
		mkdir($dir, 0750, true);

		file_put_contents($dir . '/00-base.yaml', <<<'YAML'
apiVersion: cacti.net/v1alpha1
kind: CactiConfig
spec:
  settings:
    values:
      poller_interval: 300
      cron_interval: 300
  devices:
    - hostname: edge-01.example.net
      site: sjc
      snmpVersion: 2
      community: ${SNMP_COMM:-public}
YAML);

		file_put_contents($dir . '/10-extra.yaml', <<<'YAML'
apiVersion: cacti.net/v1alpha1
kind: CactiConfig
spec:
  sites:
    - name: sjc
      timezone: UTC
  devices:
    - hostname: edge-01.example.net
      description: Edge Router 01
    - hostname: edge-02.example.net
      site: sjc
      snmpVersion: 2
      community: vault:cacti/snmp#edge
YAML);

		try {
			$merged = FragmentMerger::mergeSources($dir, MergePolicy::STRICT, MergePolicy::LIST_MERGE_BY_KEY);

			expect($merged['files'])->toHaveCount(2);
			expect($merged['files'][0])->toEndWith('00-base.yaml');
			expect($merged['files'][1])->toEndWith('10-extra.yaml');
			expect($merged['document']['spec']['devices'])->toHaveCount(2);
			expect($merged['document']['spec']['devices'][0]['description'])->toBe('Edge Router 01');
			expect($merged['document']['spec']['devices'][0]['site'])->toBe('sjc');
			expect($merged['placeholders'])->toHaveCount(2);

			// Add conflicting scalar file to test strict rejection vs overlay override.
			file_put_contents($dir . '/20-override.yaml', <<<'YAML'
spec:
  settings:
    values:
      poller_interval: 60
YAML);

			try {
				FragmentMerger::mergeSources($dir, MergePolicy::STRICT);
				$this->fail('Expected strict scalar conflict failure.');
			} catch (YamlException $e) {
				expect($e->getMessage())->toContain('conflicting scalar');
			}

			$overlaid = FragmentMerger::mergeSources($dir, MergePolicy::OVERLAY);
			expect($overlaid['document']['spec']['settings']['values']['poller_interval'])->toBe(60);
		} finally {
			array_map('unlink', glob($dir . '/*.yaml') ?: []);
			@rmdir($dir);
		}
	});

it('list modes and placeholder validation', function () {
		$fragments = [
			['source' => 'a.yaml', 'data' => ['tags' => ['one', 'two']]],
			['source' => 'b.yaml', 'data' => ['tags' => ['three']]],
		];

		$replaced = FragmentMerger::mergeFragments($fragments, MergePolicy::OVERLAY, MergePolicy::LIST_REPLACE);
		expect($replaced['document']['tags'])->toBe(['three']);

		$appended = FragmentMerger::mergeFragments($fragments, MergePolicy::OVERLAY, MergePolicy::LIST_APPEND);
		expect($appended['document']['tags'])->toBe(['one', 'two', 'three']);

		$bad = PlaceholderParser::inspect([
			'a' => '${file:relative/path}',
			'b' => '${bad-var}',
			'c' => 'vault:../bad',
		]);
		expect($bad['errors'])->toHaveCount(3);
		expect(PlaceholderParser::containsPlaceholder('vault:a#b'))->toBeTrue();
		expect(PlaceholderParser::containsPlaceholder('${ENV_VAR}'))->toBeTrue();
		expect(PlaceholderParser::containsPlaceholder('plain text'))->toBeFalse();
	});

it('explicit source lexical precedence and natural key promotion', function () {
		$dir = sys_get_temp_dir() . '/plugin_yaml_lex_' . bin2hex(random_bytes(4));
		mkdir($dir, 0750, true);
		file_put_contents($dir . '/a.yaml', "setting: from-a\n");
		file_put_contents($dir . '/z.yaml', "setting: from-z\n");

		try {
			// Supply z.yaml before a.yaml; lexical order applies a.yaml first and z.yaml last.
			$merged = FragmentMerger::mergeSources($dir . '/z.yaml,' . $dir . '/a.yaml', MergePolicy::OVERLAY);
			expect($merged['files'][0])->toEndWith('a.yaml');
			expect($merged['files'][1])->toEndWith('z.yaml');
			expect($merged['document']['setting'])->toBe('from-z');
		} finally {
			@unlink($dir . '/a.yaml');
			@unlink($dir . '/z.yaml');
			@rmdir($dir);
		}

		// After fragment 2 adds hostname (higher priority than id), fragment 3 with hostname r2
		// must not collapse onto r1 even though both share id=x.
		$promoted = FragmentMerger::mergeFragments(
			[
				['source' => '1.yaml', 'data' => ['devices' => [['id' => 'x']]]],
				['source' => '2.yaml', 'data' => ['devices' => [['id' => 'x', 'hostname' => 'r1']]]],
				['source' => '3.yaml', 'data' => ['devices' => [['id' => 'x', 'hostname' => 'r2']]]],
			],
			MergePolicy::OVERLAY,
			MergePolicy::LIST_MERGE_BY_KEY
		);

		expect($promoted['document']['devices'])->toHaveCount(2);
		expect($promoted['document']['devices'][0]['hostname'])->toBe('r1');
		expect($promoted['document']['devices'][1]['hostname'])->toBe('r2');

		// Reindexing collisions during key promotion must reconcile via merge policy rather than dropping fields.
		$reindexed = FragmentMerger::mergeFragments(
			[
				['source' => '1.yaml', 'data' => ['devices' => [['id' => 'a', 'keep' => 'A'], ['id' => 'b', 'other' => 'B']]]],
				['source' => '2.yaml', 'data' => ['devices' => [['id' => 'a', 'hostname' => 'shared'], ['id' => 'b', 'hostname' => 'shared']]]],
				['source' => '3.yaml', 'data' => ['devices' => [['id' => 'c', 'hostname' => 'new']]]],
			],
			MergePolicy::OVERLAY,
			MergePolicy::LIST_MERGE_BY_KEY
		);

		expect($reindexed['document']['devices'])->toHaveCount(2);
		expect($reindexed['document']['devices'][0]['hostname'])->toBe('shared');
		expect($reindexed['document']['devices'][0]['keep'])->toBe('A');
		expect($reindexed['document']['devices'][0]['other'])->toBe('B');
		expect($reindexed['document']['devices'][1]['hostname'])->toBe('new');
	});
