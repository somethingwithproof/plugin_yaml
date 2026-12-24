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
use Somethingwithproof\Yaml\Pack\PackManifest;
use Somethingwithproof\Yaml\Validation\CrossParameterValidator;

/**
 * Unit tests for CrossParameterValidator grounded in Yin et al. (ACM SOSP 2011),
 * covering both illegal single-field values and cross-parameter contradictions.
 */

it('valid casc config passes all invariants', function () {
		$doc = [
			'apiVersion' => 'cacti.net/v1alpha1',
			'kind'       => 'CactiConfig',
			'spec'       => [
				'settings' => [
					'values' => [
						'poller_interval' => 60,
						'cron_interval'   => 300,
					],
				],
				'sites' => [
					['name' => 'dc-west'],
				],
				'pollers' => [
					['name' => 'Main Poller'],
				],
				'templates' => [
					['name' => 'Generic SNMP Device', 'path' => 'templates/snmp.yaml'],
				],
				'devices' => [
					[
						'hostname'    => 'sw-1.dc-west.example',
						'site'        => 'dc-west',
						'poller'      => 'Main Poller',
						'template'    => 'Generic SNMP Device',
						'snmpVersion' => 2,
						'community'   => '${SNMP_COMMUNITY}',
					],
					[
						'hostname'       => 'fw-1.dc-west.example',
						'site'           => 'dc-west',
						'poller'         => 'Main Poller',
						'template'       => 'Generic SNMP Device',
						'snmpVersion'    => 3,
						'username'       => 'cacti-ro',
						'authProtocol'   => 'SHA256',
						'authPassword'   => '${SNMP_AUTH_PASS}',
						'privProtocol'   => 'AES256',
						'privPassphrase' => '${SNMP_PRIV_PASS}',
					],
				],
				'trees' => [
					[
						'name'  => 'Core',
						'items' => [
							[
								'header'   => 'West',
								'children' => [
									['site' => 'dc-west'],
									['device' => 'sw-1.dc-west.example'],
								],
							],
						],
					],
				],
				'plugins' => [
					'yaml' => [
						'mergePolicy' => 'strict',
						'packs'       => [
							['name' => 'linux-base', 'version' => '1.0.0', 'sourcePath' => 'packs/linux/pack.yaml', 'lockSha256' => str_repeat('a', 64)],
						],
					],
				],
			],
		];

		expect(CrossParameterValidator::validate($doc))->toBe([]);
	});

it('detects snmp cross parameter contradictions', function () {
		$doc = [
			'kind' => 'CactiConfig',
			'spec' => [
				'devices' => [
					// Illegal SNMP version
					['hostname' => 'bad-ver', 'snmpVersion' => 9],
					// SNMPv2 missing community + mixing SNMPv3 credentials
					['hostname' => 'bad-v2', 'snmpVersion' => 2, 'username' => 'oops', 'authPassword' => 'secret'],
					// SNMPv3 privProtocol without authProtocol (noAuthPriv contradiction) and missing username/passphrase + community
					[
						'hostname'     => 'bad-v3-noauthpriv',
						'snmpVersion'  => 3,
						'authProtocol' => '[None]',
						'privProtocol' => 'AES',
						'community'    => 'public',
					],
					// SNMPv3 authProtocol set without authPassword, and privPassphrase set with privProtocol [None]
					[
						'hostname'       => 'bad-v3-pass',
						'snmpVersion'    => 3,
						'username'       => 'cacti',
						'authProtocol'   => 'SHA256',
						'privProtocol'   => '[None]',
						'privPassphrase' => 'orphan-priv',
					],
					// SNMPv3 authPassword set while authProtocol is [None]
					[
						'hostname'     => 'bad-v3-authnone',
						'snmpVersion'  => 3,
						'username'     => 'cacti',
						'authProtocol' => '[None]',
						'authPassword' => 'orphan-auth',
					],
				],
			],
		];

		$errors = CrossParameterValidator::validate($doc);
		$joined = implode("\n", $errors);

		expect($joined)->toContain('snmpVersion must be one of');
		expect($joined)->toContain('requires a non-empty community string');
		expect($joined)->toContain('must not combine SNMPv3 credentials');
		expect($joined)->toContain('SNMPv3 requires a non-empty username');
		expect($joined)->toContain('cannot be enabled without an authProtocol');
		expect($joined)->toContain('requires a non-empty privPassphrase');
		expect($joined)->toContain('must not declare a v1/v2 community string');
		expect($joined)->toContain('requires a non-empty authPassword');
		expect($joined)->toContain('privPassphrase is set while privProtocol is [None]');
		expect($joined)->toContain('authPassword is set while authProtocol is [None]');
	});

it('detects interval reference and plugin policy contradictions', function () {
		$doc = [
			'kind' => 'CactiConfig',
			'spec' => [
				'settings' => [
					'values' => [
						'poller_interval' => 90,
						'cron_interval'   => 300,
					],
				],
				'sites' => [
					['name' => 'dc-east'],
				],
				'templates' => [
					['name' => 'Known Template', 'path' => 'templates/known.yaml'],
				],
				'devices' => [
					[
						'hostname' => 'router-1',
						'site'     => 'ghost-site',
						'poller'   => 'ghost-poller',
						'template' => 'ghost-template',
					],
				],
				'trees' => [
					[
						'name'  => 'Broken Tree',
						'items' => [
							['site' => 'ghost-site'],
							['device' => 'ghost-device'],
						],
					],
				],
				'plugins' => [
					'yaml' => [
						'mergePolicy' => 'invalid-mode',
						'packs'       => [
							['name' => 'dup-pack', 'version' => '1.0.0', 'lockSha256' => str_repeat('a', 64)],
							['name' => 'dup-pack', 'version' => '2.0.0'],
						],
					],
				],
			],
		];

		$errors = CrossParameterValidator::validate($doc);
		$joined = implode("\n", $errors);

		expect($joined)->toContain('must divide cron_interval');
		expect($joined)->toContain('undeclared site "ghost-site"');
		expect($joined)->toContain('undeclared poller "ghost-poller"');
		expect($joined)->toContain('undeclared template "ghost-template"');
		expect($joined)->toContain('undeclared device "ghost-device"');
		expect($joined)->toContain('unsupported policy "invalid-mode"');
		expect($joined)->toContain('duplicate pack name "dup-pack"');
		expect($joined)->toContain('lockSha256 requires a non-empty sourcePath');
	});

it('detects data query template and pack invariants', function () {
		$dqErrors = CrossParameterValidator::validate([
			'kind' => 'SnmpDataQuery',
			'spec' => [
				'oidIndexParse' => 'OID/REGEXP:^.*\\.([0-9]+)$',
				'indexOrder'    => ['ifOutOctets', 'missingField'],
				'fields'        => [
					'ifOutOctets' => [
						'name'      => 'Bytes Out',
						'direction' => 'output',
						'queryName' => 'invalid_for_snmp',
					],
				],
			],
		]);

		$dqJoined = implode("\n", $dqErrors);
		expect($dqJoined)->toContain('must not define script queryName');
		expect($dqJoined)->toContain('at least one field must have direction "input"');
		expect($dqJoined)->toContain('must have direction "input" or "input-output"');
		expect($dqJoined)->toContain('references undefined field "missingField"');
		expect($dqJoined)->toContain('requires spec.oidIndex');

		$tplErrors = CrossParameterValidator::validate([
			'kind' => 'CactiTemplateBundle',
			'spec' => [
				'objects' => [
					['ref' => 'graph_template/cpu', 'type' => 'graph_template', 'fields' => ['item' => 'ref:data_template/missing']],
					['ref' => 'graph_template/cpu', 'type' => 'graph_template', 'fields' => []],
				],
			],
		]);
		expect(implode("\n", $tplErrors))->toContain('duplicate symbolic ref');
		expect(implode("\n", $tplErrors))->toContain('dangling symbolic reference');

		$packErrors = CrossParameterValidator::validate([
			'kind'     => 'MonitoringPack',
			'metadata' => ['cactiCompat' => '0.8.8'],
			'spec'     => [],
		]);
		expect(implode("\n", $packErrors))->toContain('at least one template, dataQuery, or cascFragment');
		expect(implode("\n", $packErrors))->toContain('below minimum supported Cacti 1.2.0');
	});

it('rejects fractional intervals and blank only monitoring packs', function () {
		foreach ([30.5, '30.5', 30.0] as $fractional) {
			$errors = CrossParameterValidator::validate([
				'kind' => 'CactiConfig',
				'spec' => [
					'settings' => [
						'values' => [
							'poller_interval' => $fractional,
							'cron_interval'   => 60,
						],
					],
				],
			]);
			expect(implode("\n", $errors))->toContain('must both be positive integers');
		}

		// Valid integer and integer-string intervals continue to pass.
		expect(CrossParameterValidator::validate([
			'kind' => 'CactiConfig',
			'spec' => [
				'settings' => [
					'values' => [
						'poller_interval' => '30',
						'cron_interval'   => 60,
					],
				],
			],
		]))->toBe([]);

		$blankPack = [
			'apiVersion' => PackManifest::API_VERSION,
			'kind'       => PackManifest::KIND,
			'metadata'   => [
				'name'    => 'blank-pack',
				'version' => '1.0.0',
			],
			'spec' => [
				'templates'     => ['', '   '],
				'dataQueries'   => ["\t"],
				'cascFragments' => [''],
			],
		];

		$packErrors = CrossParameterValidator::validate($blankPack);
		expect(implode("\n", $packErrors))->toContain('at least one template, dataQuery, or cascFragment');

		expect(static function () use ($blankPack): void {
			PackManifest::fromArray($blankPack);
		})->toThrow(YamlException::class);
	});
