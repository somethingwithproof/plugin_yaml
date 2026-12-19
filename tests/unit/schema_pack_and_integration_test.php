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

use Somethingwithproof\Yaml\Cli\CliRunner;
use Somethingwithproof\Yaml\Integration\ApiResources;
use Somethingwithproof\Yaml\Integration\CascProvider;
use Somethingwithproof\Yaml\Integration\DoctorChecks;
use Somethingwithproof\Yaml\Integration\McpAbilities;
use Somethingwithproof\Yaml\Log;
use Somethingwithproof\Yaml\Merge\MergePolicy;
use Somethingwithproof\Yaml\Pack\PackManifest;
use Somethingwithproof\Yaml\Pack\PackService;
use Somethingwithproof\Yaml\Pages;
use Somethingwithproof\Yaml\Repository\YamlStateRepository;
use Somethingwithproof\Yaml\Schema\ReferenceRenderer;
use Somethingwithproof\Yaml\Schema\SchemaGenerator;
use Somethingwithproof\Yaml\Schema\StaticSchemaLoader;
use Somethingwithproof\Yaml\Service\YamlService;
use Somethingwithproof\Yaml\Settings;
use Somethingwithproof\Yaml\Ui\PagesRenderer;

/**
 * Unit tests covering JSON Schema generation, Reference rendering, Monitoring
 * Packs, YamlService, CLI subcommands, Console UI renderer, and decoupled
 * ecosystem hooks (CasC, Doctor, MCP, API).
 */

function wm_test_schema_pack_and_integration_test_removeTree(string $dir) {
		if (!is_dir($dir)) {
			return;
		}

		$items = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
			\RecursiveIteratorIterator::CHILD_FIRST
		);

		foreach ($items as $item) {
			if ($item instanceof \SplFileInfo) {
				if ($item->isDir()) {
					@rmdir($item->getPathname());
				} else {
					@unlink($item->getPathname());
				}
			}
		}

		@rmdir($dir);
	}

it('schema discovery generation and reference rendering', function () {
		$pluginRoot = dirname(__DIR__, 2);
		$static     = StaticSchemaLoader::discover('', [$pluginRoot . '/schema/yaml.schema.yaml']);
		expect($static)->toHaveKey('yaml');
		expect($static['yaml']['config'])->toHaveKey('mergePolicy');
		expect($static['yaml']['state']['installedPacksCount']['readOnly'])->toBeTrue();

		$merged = SchemaGenerator::mergeDescriptors($static, [
			[
				'plugin'        => 'thold',
				'schemaVersion' => '1.0',
				'title'         => 'Thresholds',
				'description'   => 'Threshold templates and alerting rules.',
				'config'        => [
					'baselineThresholds' => ['type' => 'array', 'description' => 'Declarative threshold rules.'],
				],
				'state' => [
					'triggeredCount' => ['type' => 'integer', 'description' => 'Active breached thresholds.'],
				],
			],
		]);

		$schema = SchemaGenerator::generate($merged);
		expect($schema['$schema'])->toBe(SchemaGenerator::DRAFT_2020_12);
		expect($schema['properties']['spec']['properties']['plugins']['properties'])->toHaveKey('yaml');
		expect($schema['properties']['spec']['properties']['plugins']['properties'])->toHaveKey('thold');
		expect($schema['$defs']['pluginState']['properties'])->toHaveKey('thold');

		$json = SchemaGenerator::toJson($merged);
		expect(json_decode($json, true))->not->toBeNull();

		$md = ReferenceRenderer::renderMarkdown($merged);
		expect($md)->toContain('Declarative Config (`spec.plugins.yaml`)');
		expect($md)->toContain('Runtime State (Read-Only)');

		$html = ReferenceRenderer::renderHtml($merged);
		expect($html)->toContain('Declarative Config');
		expect($html)->toContain('Runtime State (Read-Only)');
		expect(ReferenceRenderer::renderHtml([]))->toContain('No plugin schemas');
		expect(ReferenceRenderer::renderMarkdown([]))->toContain('No plugin schemas');
	});

it('monitoring pack lifecycle and lockfile verification', function () {
		$root      = sys_get_temp_dir() . '/plugin_yaml_pack_' . bin2hex(random_bytes(4));
		$packDir   = $root . '/pack';
		$cactiRoot = $root . '/cacti';
		mkdir($packDir . '/templates', 0750, true);
		mkdir($packDir . '/queries', 0750, true);
		mkdir($packDir . '/casc.d', 0750, true);
		mkdir($cactiRoot . '/resource/snmp_queries', 0750, true);

		file_put_contents($packDir . '/templates/cpu.yaml', <<<'YAML'
apiVersion: cacti.yaml/v1
kind: CactiTemplateBundle
metadata:
  name: cpu_pack
spec:
  objects:
    - ref: gprint_preset/normal
      type: gprint_preset
      fields:
        name: Normal
        gprint_text: '%8.2lf %s'
YAML);

		file_put_contents($packDir . '/queries/if.yaml', <<<'YAML'
apiVersion: cacti.yaml/v1
kind: SnmpDataQuery
metadata:
  name: pack-if
  outputFile: resource/snmp_queries/pack_if.xml
spec:
  oidIndex: .1.3.6.1.2.1.2.2.1.1
  indexOrder: [ifIndex]
  indexOrderType: numeric
  fields:
    ifIndex:
      name: Index
      method: walk
      source: value
      direction: input
      oid: .1.3.6.1.2.1.2.2.1.1
YAML);

		file_put_contents($packDir . '/casc.d/00-site.yaml', <<<'YAML'
apiVersion: cacti.net/v1alpha1
kind: CactiConfig
spec:
  sites:
    - name: pack-site
YAML);

		try {
			$packService = new PackService(null, $cactiRoot);
			$exported    = $packService->export($packDir, 'linux-pack', '1.2.0', 'Linux baseline pack');
			$manifestPath = $packDir . '/pack.yaml';
			file_put_contents($manifestPath, $exported['manifestYaml']);

			$manifestObj = PackManifest::fromYaml($exported['manifestYaml']);
			expect($manifestObj->name)->toBe('linux-pack');
			expect($manifestObj->version)->toBe('1.2.0');

			$validated = $packService->validate($manifestPath, false);
			expect($validated['valid'])->toBeTrue();

			$plan = $packService->plan($manifestPath);
			expect($plan['errors'])->toBe([]);
			expect(strlen($plan['planHash']))->toBe(64);

			// Wrong confirmation hash must fail cleanly.
			$badApply = $packService->apply($manifestPath, 'deadbeef');
			expect($badApply['succeeded'])->toBeFalse();

			$mixed = $packService->apply($manifestPath, $plan['planHash'], 'ci-admin', 'cli');
			expect($mixed['succeeded'])->toBeFalse();
			expect(implode(' ', $mixed['errors']))->toContain('Data Query XML only');
			expect($cactiRoot . '/resource/snmp_queries/pack_if.xml')->not->toBeFile();
			expect($packDir . '/' . PackService::LOCKFILE_NAME)->not->toBeFile();
			file_put_contents($packDir . '/' . PackService::LOCKFILE_NAME, $exported['lockYaml']);

			// Validating with --require-lock now passes.
			$locked = $packService->validate($manifestPath, true);
			expect($locked['valid'])->toBeTrue();

			// Tampering an artifact breaks lockfile verification.
			file_put_contents($packDir . '/casc.d/00-site.yaml', "apiVersion: cacti.net/v1alpha1\nkind: CactiConfig\nspec:\n  sites:\n    - name: tampered\n");
			$tampered = $packService->validate($manifestPath, true);
			expect($tampered['valid'])->toBeFalse();
			expect(implode("\n", $tampered['errors']))->toContain('Lockfile SHA-256 mismatch');

			// Deploy the supported query alone in its own pack.
			unlink($packDir . '/casc.d/00-site.yaml');
			unlink($packDir . '/templates/cpu.yaml');
			unlink($packDir . '/' . PackService::LOCKFILE_NAME);
			$queryPack = $packService->export($packDir, 'query-pack');
			file_put_contents($manifestPath, $queryPack['manifestYaml']);
			$queryPlan = $packService->plan($manifestPath);
			$missing = (new PackService())->apply($manifestPath, $queryPlan['planHash']);
			expect($missing['succeeded'])->toBeFalse();
			expect($missing['writtenFiles'])->toBe([]);

			$installed = $packService->apply($manifestPath, $queryPlan['planHash']);
			expect($installed['succeeded'])->toBeTrue();
			expect($installed['writtenFiles'])->toBe(['resource/snmp_queries/pack_if.xml', PackService::LOCKFILE_NAME]);
			expect($cactiRoot . '/resource/snmp_queries/pack_if.xml')->toBeFile();
			expect(file_get_contents($packDir . '/' . PackService::LOCKFILE_NAME))->toBe($queryPack['lockYaml']);
			// XML entity escaping can expand a valid query beyond the YAML input limit.
			unlink($packDir . '/' . PackService::LOCKFILE_NAME);
			$queryPath = $packDir . '/queries/if.yaml';
			$input = (string) file_get_contents($queryPath);
			$input = str_replace("spec:\n", "spec:\n  description: \"" . str_repeat('&', 1_000_000) . "\"\n", $input);
			file_put_contents($queryPath, $input);
			$expanded = $packService->plan($manifestPath);
			expect($packService->apply($manifestPath, $expanded['planHash'])['succeeded'])->toBeTrue();
			$xmlPath = $cactiRoot . '/resource/snmp_queries/pack_if.xml';
			clearstatcache(true, $xmlPath);
			expect(filesize($xmlPath))->toBeGreaterThan(4_194_304);
			expect($packService->apply($manifestPath, $expanded['planHash'])['succeeded'])->toBeTrue();
		} finally {
			wm_test_schema_pack_and_integration_test_removeTree($root);
		}
	});

it('explicit pack connection owns its transaction', function () {
		$pdo = new \PDO('sqlite::memory:');
		$pdo->exec('CREATE TABLE seen (id INTEGER)');
		$repo = new YamlStateRepository($pdo);
		expect($repo->beginPackTransaction())->toBeTrue();
		$pdo->exec('INSERT INTO seen VALUES (1)');
		expect($repo->commitPackTransaction())->toBeTrue();
		expect($pdo->inTransaction())->toBeFalse();
		expect($repo->beginPackTransaction())->toBeTrue();
		$pdo->exec('INSERT INTO seen VALUES (2)');
		$pdo->rollBack();
		expect($repo->rollbackPackTransaction())->toBeTrue();
		expect((int) $pdo->query('SELECT COUNT(*) FROM seen')->fetchColumn())->toBe(1);
	});

it('cli service renderer and all ecosystem hooks', function () {
		$root      = sys_get_temp_dir() . '/plugin_yaml_cli_' . bin2hex(random_bytes(4));
		$cactiRoot = $root . '/cacti';
		$fragDir   = $root . '/casc.d';
		mkdir($cactiRoot . '/resource/snmp_queries', 0750, true);
		mkdir($fragDir, 0750, true);

		$fragFile = $fragDir . '/00-config.yaml';
		file_put_contents($fragFile, <<<'YAML'
apiVersion: cacti.net/v1alpha1
kind: CactiConfig
spec:
  settings:
    values:
      poller_interval: 300
      cron_interval: 300
  sites:
    - name: cli-site
YAML);

		$queryFile = $root . '/query.yaml';
		file_put_contents($queryFile, <<<'YAML'
apiVersion: cacti.yaml/v1
kind: SnmpDataQuery
metadata:
  name: cli-if
  outputFile: resource/snmp_queries/cli_if.xml
spec:
  oidIndex: .1.3.6.1.2.1.2.2.1.1
  indexOrder: [ifIndex]
  indexOrderType: numeric
  fields:
    ifIndex:
      name: Index
      method: walk
      source: value
      direction: input
      oid: .1.3.6.1.2.1.2.2.1.1
YAML);

		try {
			$settings = Settings::fromRow([
				'yaml_source_paths'          => $fragDir,
				'yaml_merge_policy'          => 'strict',
				'yaml_pack_dir'              => $root,
				'yaml_uninstall_keep_tables' => 'on',
			]);
			expect($settings->sourcePaths)->toBe([$fragDir]);
			expect($settings->mergePolicy)->toBe(MergePolicy::STRICT);
			expect($settings->uninstallKeepTables)->toBeTrue();
			expect(Settings::form())->toHaveKey('yaml_merge_policy');
			expect(Pages::realms())->toHaveCount(3);
			expect(Pages::menu())->toHaveCount(3);
			expect(Pages::navigation())->toHaveCount(3);
			expect(Pages::upgradeTriggers())->toContain('plugins.php');

			Log::info('info-test');
			Log::warning('warn-test');
			Log::error('err-test');
			expect($GLOBALS['__yaml_log'])->not->toBeEmpty();

			$pluginDir = dirname(__DIR__, 2);
			$service   = new YamlService($settings, new YamlStateRepository(false), $cactiRoot, $pluginDir);
			$runner    = new CliRunner($service);

			expect($runner->run(['help'])['exitCode'])->toBe(0);
			expect($runner->run(['unknown-cmd'])['exitCode'])->toBe(2);

			$schemaOut = $root . '/cacti-casc.schema.json';
			expect($runner->run(['schema', '--out=' . $schemaOut])['exitCode'])->toBe(0);
			expect($schemaOut)->toBeFile();
			expect($runner->run(['schema', '--reference=markdown'])['exitCode'])->toBe(0);

			$xmlOut  = $root . '/compiled_query.xml';
			$yamlOut = $root . '/decompiled_query.yaml';
			expect($runner->run(['compile', '--in=' . $queryFile, '--out=' . $xmlOut])['exitCode'])->toBe(0);
			expect($runner->run(['decompile', '--in=' . $xmlOut, '--out=' . $yamlOut, '--name=resource/snmp_queries/cli_if.xml'])['exitCode'])->toBe(0);
			expect($runner->run(['merge', '--source=' . $fragDir])['exitCode'])->toBe(0);
			expect($runner->run(['validate', '--source=' . $fragDir])['exitCode'])->toBe(0);

			$dryReload = $runner->run(['reload', '--source=' . $fragDir, '--dry-run']);
			expect($dryReload['exitCode'])->toBe(0);
			expect($dryReload['stdout'])->toMatch('/planHash=([a-f0-9]{64})/');
			preg_match('/planHash=([a-f0-9]{64})/', $dryReload['stdout'], $m);
			$planHash = $m[1];

			$applyReload = $runner->run(['reload', '--source=' . $fragDir, '--confirm=' . $planHash]);
			expect($applyReload['exitCode'])->toBe(1);
			expect($applyReload['stderr'])->toContain('CasC');

			// Verify standalone reload writes SnmpDataQuery XML.
			$dryQuery = $service->reload($queryFile, true);
			expect($dryQuery['succeeded'])->toBeTrue();
			$appliedQuery = $service->reload($queryFile, false, $dryQuery['planHash']);
			expect($appliedQuery['succeeded'])->toBeTrue();
			expect($cactiRoot . '/resource/snmp_queries/cli_if.xml')->toBeFile();

			// Verify Console UI renderer outputs escaped HTML cleanly.
			$viewHtml = PagesRenderer::renderViewPage($service->exportRedactedState(), $service->discoverSchemas(), [], []);
			expect($viewHtml)->toContain('Current Configuration');
			$adminHtml = PagesRenderer::renderAdminPlan($planHash, "a: 1\n", [], 'Ready');
			expect($adminHtml)->toContain('Confirm &amp; Apply Reload');
			$errHtml = PagesRenderer::renderOperatorResult(null, null, ['bad <script>']);
			expect($errHtml)->toContain('&lt;script&gt;');

			// Verify decoupled CasC hooks (plain array descriptor mode AND duck-typed registrar).
			$factory = static fn (): YamlService => $service;
			$providers = CascProvider::registerProvider([], $factory);
			expect($providers)->toBeArray();
			expect($providers)->toHaveKey('yaml');
			expect(($providers['yaml']['validate'])(['mergePolicy' => 'strict']))->toBe([]);
			expect(($providers['yaml']['validate'])(['mergePolicy' => 'bogus']))->not->toBeEmpty();
			expect(($providers['yaml']['export'])(['omitSecrets' => true]))->toBeArray();
			expect(($providers['yaml']['plan'])(['mergePolicy' => 'overlay'], []))->not->toBeEmpty();
			expect(($providers['yaml']['apply'])(['mergePolicy' => 'overlay'], $planHash, [])['ok'])->toBeTrue();

			$compilers = CascProvider::registerTemplateCompilers([]);
			expect($compilers)->toHaveCount(1);
			expect($compilers[0]['extensions'])->toBe(['yaml', 'yml']);
			$compiledXml = ($compilers[0]['compile'])(<<<'YAML'
apiVersion: cacti.yaml/v1
kind: CactiTemplateBundle
metadata:
  name: hook_bundle
spec:
  objects:
    - ref: gprint_preset/normal
      type: gprint_preset
      fields:
        name: Normal
        gprint_text: '%8.2lf %s'
YAML);
			expect($compiledXml)->toBeString();
			expect($compiledXml)->toContain('<cacti>');

			$described = CascProvider::describeSchema([], $pluginDir);
			expect($described)->toHaveCount(1);
			expect($described[0]['plugin'])->toBe('yaml');

			// Verify Doctor checks in mode=list (no factory calls) and mode=run.
			$factoryCalls = 0;
			$listChecks   = DoctorChecks::build(
				static function () use ($service, &$factoryCalls): YamlService {
					$factoryCalls++;

					return $service;
				},
				static function () use ($settings, &$factoryCalls): Settings {
					$factoryCalls++;

					return $settings;
				},
				$cactiRoot,
				['mode' => 'list', 'plugin' => 'yaml']
			);
			expect($factoryCalls)->toBe(0);
			expect($listChecks)->toHaveCount(3);

			foreach ($listChecks as $check) {
				expect($check['id'])->toStartWith('yaml.');
				expect($check['plugin'])->toBe('yaml');
				expect($check['status'])->toBe('info');
			}

			$checks = DoctorChecks::build($factory, static fn (): Settings => $settings, $cactiRoot, ['mode' => 'run', 'plugin' => 'yaml']);
			expect($checks)->toHaveCount(3);

			foreach ($checks as $check) {
				expect($check['id'])->toStartWith('yaml.');
				expect($check['plugin'])->toBe('yaml');
				expect($check['category'])->toBe('YAML');
				expect($check['title'])->not->toBe('');
				expect($check['status'])->toBe('ok', $check['id'] . ': ' . $check['message']);
				expect($check['message'])->not->toBe('');
				expect($check['details'])->toBeArray();
				expect($check['remediation'])->toBeString();
			}

			// Verify Doctor debug info canonical section shape.
			$debugSections = DoctorChecks::debugInfo($factory, static fn (): Settings => $settings, '0.1.0');
			expect($debugSections)->toHaveCount(1);
			expect($debugSections[0]['id'])->toBe('yaml.overview');
			expect($debugSections[0]['plugin'])->toBe('yaml');
			expect($debugSections[0]['fields']['merge_policy']['value'])->toBe('strict');

			foreach ($debugSections[0]['fields'] as $fieldKey => $field) {
				expect($field['label'])->toBeString();
				expect(is_scalar($field['value']))->toBeTrue();
			}

			// Verify MCP abilities registration & execution.
			$registeredAbilities = [];
			$mockRegistrar       = new class($registeredAbilities) {
				/**
				 * Construct a test registrar capturing abilities by name.
				 *
				 * @param array<string, array<string, mixed>> $store Output map.
				 */
				public function __construct(public array &$store) {
				}

				/**
				 * Record an ability descriptor.
				 *
				 * @param string $name Ability slug.
				 * @param array<string, mixed> $spec Ability definition.
				 * @return void
				 */
				public function register(string $name, array $spec): void {
					$this->store[$name] = $spec;
				}
			};

			McpAbilities::register($mockRegistrar, $factory, static fn (int $uid): bool => $uid === 1);
			expect($registeredAbilities)->toHaveKey('yaml-get-schema');
			expect($registeredAbilities)->toHaveKey('yaml-list-packs');
			expect($registeredAbilities)->toHaveKey('yaml-validate-source');

			$schemaAbilityRes = ($registeredAbilities['yaml-get-schema']['execute'])(1, new \stdClass());
			expect($schemaAbilityRes['plugins'])->toContain('yaml');
			$packsAbilityRes = ($registeredAbilities['yaml-list-packs']['execute'])(1, new \stdClass());
			expect($packsAbilityRes['count'])->toBe(0);
			$valAbilityRes = ($registeredAbilities['yaml-validate-source']['execute'])(1, new \stdClass());
			expect($valAbilityRes['valid'])->toBeTrue();

			// Verify canonical plugin_rest resource descriptors.
			$apiResources = ApiResources::register([], $factory);
			expect($apiResources)->toHaveCount(2);
			expect($apiResources[0]['plugin'])->toBe('yaml');
			expect($apiResources[0]['collection'])->toBe('yamlPacks');
			expect($apiResources[0]['realm_read'])->toBe('yaml_view.php');
			expect(($apiResources[0]['handlers']['list'])(['user_id' => 1]))->toBe([]);
			expect(($apiResources[0]['handlers']['get'])('missing', ['user_id' => 1]))->toBeNull();

			expect($apiResources[1]['plugin'])->toBe('yaml');
			expect($apiResources[1]['collection'])->toBe('yamlSchema');
			expect($apiResources[1]['realm_read'])->toBe('yaml_view.php');
			expect(($apiResources[1]['handlers']['list'])(['user_id' => 1]))->toHaveCount(1);
			expect(($apiResources[1]['handlers']['get'])('current', ['user_id' => 1]))->toHaveKey('$schema');
			expect(($apiResources[1]['handlers']['get'])('unknown', ['user_id' => 1]))->toBeNull();

			// Verify setup.php metadata (including quoted INFO longname) & standalone hook wrappers.
			$versionInfo = plugin_yaml_version();
			expect($versionInfo['name'])->toBe('yaml');
			expect($versionInfo['longname'])->toBe('YAML Templates, Schema & CasC Fragments');
			expect(\Somethingwithproof\Yaml\Schema::HOOKS)->toHaveKey('doctor_register_debug_info');
			expect(yaml_php_supported())->toBeTrue();
			expect(yaml_verify_csrf())->toBeTrue();

			$hookChecks = yaml_doctor_register_checks(['mode' => 'list', 'plugin' => 'yaml']);
			expect($hookChecks)->toHaveCount(3);
			expect($hookChecks)->not->toHaveKey('mode');

			$hookDebug = yaml_doctor_register_debug_info(['plugin' => 'yaml']);
			expect($hookDebug)->toHaveCount(1);
			expect($hookDebug)->not->toHaveKey('plugin');
			expect($hookDebug[0]['id'])->toBe('yaml.overview');
		} finally {
			wm_test_schema_pack_and_integration_test_removeTree($root);
		}
	});
