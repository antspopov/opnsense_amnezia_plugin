<?php

/*
 * Copyright (C) 2024 AmneziaWG Plugin
 * All rights reserved.
 */

namespace OPNsense\AmneziaWG\Api;

use OPNsense\Base\ApiControllerBase;
use OPNsense\Core\Backend;
use OPNsense\Core\Config;

class ImportController extends ApiControllerBase
{
    public function parseAction()
    {
        if (!$this->request->isPost()) {
            return ['status' => 'failed', 'message' => 'Invalid request method'];
        }

        $config = '';
        $body = $this->request->getJsonRawBody();
        if (is_array($body) && isset($body['config'])) {
            $config = (string)$body['config'];
        }
        if ($config === '') {
            $config = (string)$this->request->getPost('config', null, '');
        }
        if (trim($config) === '') {
            return ['status' => 'failed', 'message' => 'No configuration provided'];
        }

        return $this->importConfig($config, true);
    }

    private function importConfig($config, $persist)
    {
        [$text, $unwrapError] = $this->unwrapConfig($config);
        if ($unwrapError !== null) {
            return ['status' => 'failed', 'message' => $unwrapError];
        }

        $parsed = $this->parseAmneziaWGConfig($text);
        if ($parsed === false) {
            return [
                'status' => 'failed',
                'message' => 'Need a configuration with [Interface] PrivateKey and [Peer] PublicKey. A vpn:// link is accepted when it contains that text.',
            ];
        }

        $model = new \OPNsense\AmneziaWG\Instance();
        $node = $model->instances->instance->add();
        foreach ($parsed['fields'] as $field => $value) {
            $node->$field = $value;
        }

        $errors = $this->validationErrors($model);
        $dnsErrors = array_filter($errors, function ($error) {
            return str_starts_with($error, 'dns:');
        });
        if ($dnsErrors && count($dnsErrors) === count($errors)) {
            $node->dns = '';
            $parsed['notes'][] = 'DNS was not stored because it is not a list of IP addresses.';
            $errors = $this->validationErrors($model);
        }
        if ($errors) {
            return ['status' => 'failed', 'message' => implode(' ', $errors)];
        }

        if (!$persist) {
            return ['status' => 'ok', 'message' => 'valid', 'name' => (string)$node->name, 'notes' => $parsed['notes']];
        }

        $cnf = Config::getInstance();
        $cnf->lock();
        $model->serializeToConfig();
        $cnf->save();
        $cnf->unlock();

        $uuid = (string)$node->getAttribute('uuid');
        $general = new \OPNsense\AmneziaWG\General();
        if ((string)$general->enabled === '1' && (string)$node->enabled === '1' && $uuid !== '') {
            (new Backend())->configdRun('amneziawg reconfigure ' . $uuid);
        }

        $message = 'Imported ' . (string)$node->name;
        if ($parsed['notes']) {
            $message .= '. ' . implode(' ', $parsed['notes']);
        }

        return ['status' => 'ok', 'message' => $message, 'uuid' => $uuid];
    }

    private function validationErrors($model)
    {
        $errors = [];
        foreach ($model->performValidation() as $msg) {
            $field = preg_replace('/^.*\./', '', (string)$msg->getField());
            $message = preg_replace('/[A-Za-z0-9+\/=]{40,}/', '[redacted]', (string)$msg->getMessage());
            $errors[] = $field . ': ' . $message;
        }
        return $errors;
    }

    private function unwrapConfig($config_text)
    {
        $text = preg_replace('/^\xEF\xBB\xBF/', '', (string)$config_text);
        $text = str_replace(["\r\n", "\r"], "\n", trim($text));
        if (stripos($text, 'vpn://') === 0) {
            $decoded = $this->decodeVpnUrl($text);
            if ($decoded === null) {
                return [null, 'Could not read the vpn:// link. Paste the [Interface] / [Peer] configuration text instead.'];
            }
            $text = str_replace(["\r\n", "\r"], "\n", trim($decoded));
        }

        $trim = ltrim($text);
        if ($trim !== '' && ($trim[0] === '{' || $trim[0] === '[')) {
            $json = json_decode($text, true);
            if (is_array($json)) {
                $found = $this->findConfString($json);
                if ($found !== null) {
                    $text = str_replace(["\r\n", "\r"], "\n", $found);
                }
            }
        }

        return [$text, null];
    }

    private function decodeVpnUrl($url)
    {
        $payload = substr(trim($url), 6);
        $payload = strtr($payload, '-_', '+/');
        $raw = base64_decode($payload, true);
        if ($raw === false || $raw === '') {
            return null;
        }

        $candidates = [$raw];
        if (strlen($raw) > 4) {
            $candidates[] = substr($raw, 4);
        }
        foreach ($candidates as $blob) {
            $out = @zlib_decode($blob);
            if (!is_string($out) || $out === '') {
                $out = @gzuncompress($blob);
            }
            if (is_string($out) && $out !== '') {
                return $out;
            }
        }
        if (str_contains($raw, '[Interface]') || str_starts_with(ltrim($raw), '{')) {
            return $raw;
        }
        return null;
    }

    private function findConfString($value)
    {
        if (is_string($value) && str_contains($value, '[Interface]')) {
            return $value;
        }
        if (!is_array($value)) {
            return null;
        }
        foreach ($value as $item) {
            $found = $this->findConfString($item);
            if ($found !== null) {
                return $found;
            }
        }
        return null;
    }

    private function parseAmneziaWGConfig($config_text)
    {
        $interface_section = false;
        $peer_section = false;
        $peer_count = 0;
        $parsed = [
            'fields' => [],
            'notes' => [],
        ];
        $interface_map = [
            'privatekey' => 'private_key', 'listenport' => 'listen_port', 'address' => 'address',
            'dns' => 'dns', 'table' => 'table', 'postup' => 'postup', 'preup' => 'preup', 'mtu' => 'mtu',
            'jc' => 'jc', 'jmin' => 'jmin', 'jmax' => 'jmax',
            's1' => 's1', 's2' => 's2', 's3' => 's3', 's4' => 's4',
            'h1' => 'h1', 'h2' => 'h2', 'h3' => 'h3', 'h4' => 'h4',
            'i1' => 'i1', 'i2' => 'i2', 'i3' => 'i3', 'i4' => 'i4', 'i5' => 'i5',
            'headerprotectionkey' => 'header_protection_key',
            'contentpaddingaddition' => 'content_padding_addition',
            'rekeyaftertime' => 'rekey_after_time', 'rekeytimeout' => 'rekey_timeout',
            'rejectaftertime' => 'reject_after_time', 'keepalivetimeout' => 'keepalive_timeout',
            'maxhandshakeattempts' => 'max_handshake_attempts',
            'randomtrailers' => 'random_trailers', 'disablecookies' => 'disable_cookies',
        ];
        $peer_map = [
            'publickey' => 'peer_public_key', 'presharedkey' => 'peer_preshared_key',
            'allowedips' => 'peer_allowed_ips', 'endpoint' => 'peer_endpoint',
            'persistentkeepalive' => 'peer_persistent_keepalive', 'routes' => 'peer_routes',
        ];
        $list_fields = ['address' => true, 'dns' => true, 'peer_allowed_ips' => true];

        foreach (explode("\n", $config_text) as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#') || str_starts_with($line, ';')) {
                continue;
            }
            $section = strtolower($line);
            if ($section === '[interface]') {
                $interface_section = true;
                $peer_section = false;
                continue;
            }
            if ($section === '[peer]') {
                $interface_section = false;
                $peer_section = true;
                $peer_count++;
                continue;
            }
            if (!str_contains($line, '=')) {
                continue;
            }
            [$key, $value] = explode('=', $line, 2);
            $key = strtolower(preg_replace('/[^a-z0-9]/i', '', trim($key)));
            $value = trim($value);
            if ($value === '') {
                continue;
            }

            $field = null;
            if ($interface_section && $key === 'userland') {
                $parsed['fields']['userland'] = ($value === 'true' || $value === '1') ? '1' : '0';
                continue;
            } elseif ($interface_section && isset($interface_map[$key])) {
                $field = $interface_map[$key];
            } elseif ($peer_section && $peer_count === 1 && isset($peer_map[$key])) {
                $field = $peer_map[$key];
            }
            if ($field === null) {
                continue;
            }
            if (isset($list_fields[$field]) && isset($parsed['fields'][$field])) {
                $parsed['fields'][$field] .= ',' . $value;
            } else {
                $parsed['fields'][$field] = $value;
            }
        }

        if ($peer_count > 1) {
            $parsed['notes'][] = 'Only the first peer was imported.';
        }
        if (empty($parsed['fields']['private_key']) || empty($parsed['fields']['peer_public_key']) || empty($parsed['fields']['peer_endpoint'])) {
            return false;
        }

        foreach (['address', 'dns', 'peer_allowed_ips'] as $field) {
            if (!empty($parsed['fields'][$field])) {
                $parts = array_filter(array_map('trim', explode(',', $parsed['fields'][$field])), function ($part) {
                    return $part !== '';
                });
                $parsed['fields'][$field] = implode(',', $parts);
            }
        }

        $allowed = $parsed['fields']['peer_allowed_ips'] ?? '';
        $table = strtolower($parsed['fields']['table'] ?? '');
        $captures_default = str_contains($allowed, '0.0.0.0/0') || str_contains($allowed, '::/0');
        if ($table === '' || $table === 'auto') {
            $parsed['fields']['table'] = 'off';
            if ($captures_default) {
                $parsed['notes'][] = 'Routing table was set to off so this firewall keeps its current default route.';
            }
        } elseif ($table !== 'off' && $captures_default) {
            $parsed['fields']['enabled'] = '0';
            $parsed['notes'][] = 'Instance was left disabled because this routing table would replace the default route.';
        }

        $header_compat = ($parsed['fields']['h1'] ?? '') === '1'
            && ($parsed['fields']['h2'] ?? '') === '2'
            && ($parsed['fields']['h3'] ?? '') === '3'
            && ($parsed['fields']['h4'] ?? '') === '4'
            && !empty($parsed['fields']['header_protection_key']);
        if ($header_compat) {
            $parsed['fields']['userland'] = '1';
            $parsed['notes'][] = 'Started in userspace: the kernel module rejects H1-H4 values 1-4 used with header protection.';
        }

        $number = $this->getNextInstanceNumber();
        $parsed['fields']['name'] = 'awg' . $number;
        $parsed['fields']['instance'] = (string)$number;
        $parsed['fields']['enabled'] = $parsed['fields']['enabled'] ?? '1';
        $parsed['fields']['description'] = 'Imported';

        return $parsed;
    }

    private function getNextInstanceNumber()
    {
        $used_numbers = [];
        $instanceModel = new \OPNsense\AmneziaWG\Instance();
        foreach ($instanceModel->instances->instance->iterateItems() as $instance) {
            if ($instance->getInternalIsVirtual()) {
                continue;
            }
            $used_numbers[] = (int)(string)$instance->instance;
        }

        $next_number = 0;
        while (in_array($next_number, $used_numbers, true)) {
            $next_number++;
        }
        return $next_number;
    }
}
