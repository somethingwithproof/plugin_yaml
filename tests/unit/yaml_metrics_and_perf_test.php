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

use Somethingwithproof\Yaml\Merge\FragmentMerger;
use Somethingwithproof\Yaml\Merge\MergePolicy;
use Somethingwithproof\Yaml\Metrics\YamlMetricsCollector;
use Somethingwithproof\Yaml\Repository\YamlStateRepository;
use Somethingwithproof\Yaml\Service\YamlService;
use Somethingwithproof\Yaml\Settings;

/**
 * Unit tests for YamlMetricsCollector, script-server formatting, and
 * multi-fragment indexed list merging edge cases.
 */

it('yaml metrics collector renders all cacti fields and handles errors', function () {
		$pluginRoot = dirname(__DIR__, 2);
		$service    = new YamlService(
			Settings::fromRow([]),
			new YamlStateRepository(false),
			'',
			$pluginRoot
		);

		$packs = [
			['name' => 'network-core', 'status' => 'applied'],
			['name' => 'storage-san', 'status' => 'valid'],
			['name' => 'broken-pack', 'status' => 'failed'],
		];
		$audits = [
			[
				'status'       => 'failed',
				'summary_json' => json_encode([
					'compileMs' => 12.345,
					'mergeMs'   => 4.567,
					'errors'    => ['err1', 'err2'],
				]),
			],
		];

		$collector = new YamlMetricsCollector(
			$service,
			static fn (): array => $packs,
			static fn (): array => $audits
		);

		$collected = $collector->collect();
		expect($collected['packs_total'])->toBe(3);
		expect($collected['packs_valid'])->toBe(2);
		expect($collected['schema_providers'])->toBeGreaterThanOrEqual(1);
		expect($collected['schema_properties'])->toBeGreaterThanOrEqual(1);
		expect($collected['last_compile_ms'])->toBe(12.35);
		expect($collected['last_merge_ms'])->toBe(4.57);
		expect($collected['validation_errors'])->toBe(2);

		$line = $collector->render();
		expect($line)->toContain('packs_total:3');
		expect($line)->toContain('packs_valid:2');
		expect($line)->toContain('schema_providers:' . $collected['schema_providers']);
		expect($line)->toContain('schema_properties:' . $collected['schema_properties']);
		expect($line)->toContain('last_compile_ms:12.35');
		expect($line)->toContain('last_merge_ms:4.57');
		expect($line)->toContain('validation_errors:2');

		// Verify single-metric selection and unknown field fallback.
		expect($collector->render('packs_total'))->toBe('3');
		expect($collector->render('last_compile_ms'))->toBe('12.35');
		expect($collector->render('nonexistent_field'))->toBe('U');

		// Verify error path returns RRDtool unknown ('U') values rather than false zeros.
		$failing = new YamlMetricsCollector(
			$service,
			static function (): array {
				throw new \RuntimeException('DB unavailable');
			}
		);
		expect($failing->render())->toBe('packs_total:U packs_valid:U schema_providers:U schema_properties:U last_compile_ms:U last_merge_ms:U validation_errors:U');
		expect($failing->render('packs_total'))->toBe('U');
	});

it('yaml service records compile merge and validation telemetry', function () {
		$pluginRoot = dirname(__DIR__, 2);
		$service    = new YamlService(
			Settings::fromRow([]),
			new YamlStateRepository(false),
			'',
			$pluginRoot
		);

		$dir = sys_get_temp_dir() . '/plugin_yaml_metrics_' . bin2hex(random_bytes(4));
		mkdir($dir, 0750, true);

		try {
			$file = $dir . '/config.yaml';
			file_put_contents($file, "apiVersion: cacti.net/v1alpha1\nkind: CactiConfig\nspec:\n  devices:\n    - hostname: r1\n      snmpVersion: 2\n");

			$validation = $service->validateSource($file);
			expect($validation['valid'])->toBeFalse();
			expect($service->lastMergeMs())->not->toBeNull();
			expect($service->lastValidationErrors() ?? 0)->toBeGreaterThanOrEqual(1);

			$dqYaml = <<<'YAML'
apiVersion: cacti.yaml/v1
kind: SnmpDataQuery
metadata:
  name: metrics_dq
  outputFile: resource/snmp_queries/metrics_dq.xml
spec:
  name: Metrics Query
  oidIndex: .1.3.6.1.2.1.2.2.1.1
  indexOrder: [ifIndex]
  fields:
    ifIndex:
      name: Index
      method: walk
      source: value
      direction: input
      oid: .1.3.6.1.2.1.2.2.1.1
YAML;
			$compiled = $service->compileYaml($dqYaml);
			expect($compiled['kind'])->toBe('SnmpDataQuery');
			expect($service->lastCompileMs())->not->toBeNull();

			$collector = new YamlMetricsCollector($service, static fn (): array => [], static fn (): array => []);
			$metrics   = $collector->collect();
			expect($metrics['last_compile_ms'])->toBe($service->lastCompileMs());
			expect($metrics['last_merge_ms'])->toBe($service->lastMergeMs());
			expect($metrics['validation_errors'])->toBe($service->lastValidationErrors());
		} finally {
			array_map('unlink', glob($dir . '/*') ?: []);
			@rmdir($dir);
		}
	});

it('script server entry point function and no secrets', function () {
		$called_by_script_server = true;
		require_once dirname(__DIR__, 2) . '/scripts/ss_yaml_stats.php';
		expect(function_exists('ss_yaml_stats'))->toBeTrue();

		$output = ss_yaml_stats();
		expect($output)->toContain('packs_total:');
		expect($output)->toContain('validation_errors:');
		expect(strtolower($output))->not->toContain('password');
		expect(strtolower($output))->not->toContain('secret');
	});

it('indexed list merging and fallback semantics', function () {
		$fragments = [
			[
				'source' => '01.yaml',
				'data'   => [
					'devices' => [
						['hostname' => '01', 'site' => 'sjc'],
						['hostname' => '1', 'site' => 'nyc'],
					],
				],
			],
			[
				'source' => '02.yaml',
				'data'   => [
					'devices' => [
						['hostname' => '01', 'notes' => 'leading zero preserved'],
						['hostname' => '2', 'site' => 'lon'],
					],
				],
			],
		];

		$merged = FragmentMerger::mergeFragments($fragments, MergePolicy::STRICT, MergePolicy::LIST_MERGE_BY_KEY);
		expect($merged['document']['devices'])->toHaveCount(3);
		expect($merged['document']['devices'][0]['hostname'])->toBe('01');
		expect($merged['document']['devices'][0]['notes'])->toBe('leading zero preserved');
		expect($merged['document']['devices'][1]['hostname'])->toBe('1');
		expect($merged['document']['devices'][1])->not->toHaveKey('notes');
		expect($merged['document']['devices'][2]['hostname'])->toBe('2');

		// Fallback when a later fragment drops the natural key (should append cleanly).
		$fallbackFragments = [
			['source' => 'a.yaml', 'data' => ['items' => [['id' => 'a', 'v' => 1]]]],
			['source' => 'b.yaml', 'data' => ['items' => [['id' => 'b', 'v' => 2]]]],
			['source' => 'c.yaml', 'data' => ['items' => [['other' => 3]]]],
		];
		$fallback = FragmentMerger::mergeFragments($fallbackFragments, MergePolicy::OVERLAY, MergePolicy::LIST_MERGE_BY_KEY);
		expect($fallback['document']['items'])->toHaveCount(3);
		expect($fallback['document']['items'][2])->toBe(['other' => 3]);
	});
