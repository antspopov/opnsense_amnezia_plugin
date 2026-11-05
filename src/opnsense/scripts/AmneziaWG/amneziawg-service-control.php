#!/usr/local/bin/php
<?php

/*
 * Copyright (C) 2024 AmneziaWG Plugin
 * All rights reserved.
 */

require_once('script/load_phalcon.php');
require_once('util.inc');
require_once('config.inc');
require_once('interfaces.inc');
require_once('system.inc');

/**
 * Execute command with timeout
 */
function exec_with_timeout($command, $timeout = 30, &$output_text = null)
{
    $descriptorspec = array(
        0 => array("pipe", "r"),  // stdin
        1 => array("pipe", "w"),  // stdout
        2 => array("pipe", "w")   // stderr
    );
    
    $process = proc_open($command, $descriptorspec, $pipes);
    
    if (!is_resource($process)) {
        $output_text = 'failed to start command';
        return false;
    }
    
    // Set non-blocking mode
    stream_set_blocking($pipes[1], 0);
    stream_set_blocking($pipes[2], 0);
    
    $start_time = time();
    $output = '';
    $error = '';
    
    while (true) {
        $status = proc_get_status($process);
        
        if (!$status['running']) {
            break;
        }
        
        if (time() - $start_time > $timeout) {
            proc_terminate($process);
            proc_close($process);
            $output_text = trim($output . $error . "\ntimeout");
            return false;
        }
        
        // Read output
        $output .= stream_get_contents($pipes[1]);
        $error .= stream_get_contents($pipes[2]);
        
        usleep(100000); // 0.1 second
    }

    $output .= stream_get_contents($pipes[1]);
    $error .= stream_get_contents($pipes[2]);
    
    fclose($pipes[0]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    
    $return_value = proc_close($process);
    $output_text = trim($output . ($error !== '' ? "\n" . $error : ''));
    
    return $return_value === 0;
}

function amneziawg_install_gateway_route($interface)
{
    global $config;

    $opt = null;
    foreach ($config['interfaces'] ?? [] as $name => $iface) {
        if (is_array($iface) && ($iface['if'] ?? '') === $interface) {
            $opt = $name;
            break;
        }
    }
    if ($opt === null) {
        return;
    }

    $gateways = $config['OPNsense']['Gateways']['gateway_item'] ?? [];
    if (isset($gateways['interface'])) {
        $gateways = [$gateways];
    }
    foreach ($gateways as $gw) {
        if (!is_array($gw) || ($gw['interface'] ?? '') !== $opt) {
            continue;
        }
        $address = $gw['gateway'] ?? '';
        if (!filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            continue;
        }
        exec('/sbin/route delete -host ' . escapeshellarg($address) . ' -iface ' . escapeshellarg($interface));
        exec('/sbin/route add -host ' . escapeshellarg($address) . ' -iface ' . escapeshellarg($interface));
    }
}

function amneziawg_ensure_module()
{
    exec('/sbin/kldstat -q -n if_amn', $unused, $loaded);
    if ($loaded !== 0) {
        $log = '';
        if (!exec_with_timeout('/sbin/kldload if_amn', 10, $log)) {
            return $log !== '' ? $log : 'failed to load if_amn';
        }
    }
    return '';
}

function amneziawg_conf_value($value)
{
    if (is_array($value)) {
        $parts = [];
        foreach ($value as $item) {
            if (is_scalar($item) && (string)$item !== '') {
                $parts[] = (string)$item;
            }
        }
        return implode(', ', $parts);
    }
    return (string)$value;
}

/**
 * Get AmneziaWG general configuration
 */
function get_amneziawg_general_config()
{
    global $config;
    return $config['OPNsense']['amneziawg']['general'] ?? [];
}

/**
 * Get AmneziaWG instances configuration
 */
function get_amneziawg_instances_config()
{
    global $config;
    $raw_instances = $config['OPNsense']['amneziawg']['instance']['instances'] ?? [];

    
    $instances = [];
    
    // Handle the case where instances come as indexed array
    if (isset($raw_instances['instance']) && is_array($raw_instances['instance'])) {
        // Check if it's a numeric array (multiple instances) or associative (single instance)
        if (array_keys($raw_instances['instance']) !== range(0, count($raw_instances['instance']) - 1)) {
            // Single instance as associative array
            $instance_data = $raw_instances['instance'];
            if (isset($instance_data['@attributes']['uuid'])) {
                $uuid = $instance_data['@attributes']['uuid'];
                unset($instance_data['@attributes']);
                $instances[$uuid] = $instance_data;
            }
        } else {
            // Multiple instances as indexed array
            foreach ($raw_instances['instance'] as $index => $instance_data) {
                if (isset($instance_data['@attributes']['uuid'])) {
                    $uuid = $instance_data['@attributes']['uuid'];
                    unset($instance_data['@attributes']);
                    $instances[$uuid] = $instance_data;
                }
            }
        }
    }
    

    return $instances;
}

/**
 * Check if AmneziaWG is enabled
 */
function is_amneziawg_enabled()
{
    $config = get_amneziawg_general_config();
    return isset($config['enabled']) && $config['enabled'] == '1';
}

/**
 * Get AmneziaWG interface name for instance
 */
function get_amneziawg_interface($instance_number)
{
    return "awg{$instance_number}";
}

/**
 * Generate AmneziaWG configuration file for instance
 */
function generate_amneziawg_config($instance_uuid, $instance_config)
{
    $conf_content = "[Interface]\n";
    
    if (!empty($instance_config['private_key'])) {
        $conf_content .= "PrivateKey = {$instance_config['private_key']}\n";
    }
    
    if (!empty($instance_config['listen_port'])) {
        $conf_content .= "ListenPort = {$instance_config['listen_port']}\n";
    }
    
    if (!empty($instance_config['address'])) {
        $conf_content .= 'Address = ' . amneziawg_conf_value($instance_config['address']) . "\n";
    }
    
    // DNS from a client profile is kept in the model only. awg-quick feeds it to
    // resolvconf and would replace the firewall resolver.
    
    if (!empty($instance_config['table'])) {
        $conf_content .= "Table = {$instance_config['table']}\n";
    }
    
    if (!empty($instance_config['postup'])) {
        $conf_content .= "PostUp = {$instance_config['postup']}\n";
    }
    
    if (!empty($instance_config['preup'])) {
        $conf_content .= "PreUp = {$instance_config['preup']}\n";
    }
    
    if (!empty($instance_config['mtu'])) {
        $conf_content .= "MTU = {$instance_config['mtu']}\n";
    }
    
    $awg_params = [
        'jc' => 'Jc', 'jmin' => 'Jmin', 'jmax' => 'Jmax',
        's1' => 'S1', 's2' => 'S2', 's3' => 'S3', 's4' => 'S4',
        'h1' => 'H1', 'h2' => 'H2', 'h3' => 'H3', 'h4' => 'H4',
        'i1' => 'I1', 'i2' => 'I2', 'i3' => 'I3', 'i4' => 'I4', 'i5' => 'I5',
        'header_protection_key' => 'HeaderProtectionKey',
        'content_padding_addition' => 'ContentPaddingAddition',
        'rekey_after_time' => 'RekeyAfterTime',
        'rekey_timeout' => 'RekeyTimeout',
        'reject_after_time' => 'RejectAfterTime',
        'keepalive_timeout' => 'KeepaliveTimeout',
        'max_handshake_attempts' => 'MaxHandshakeAttempts',
        'random_trailers' => 'RandomTrailers',
        'disable_cookies' => 'DisableCookies',
    ];
    foreach ($awg_params as $field => $conf_key) {
        if (!isset($instance_config[$field]) || $instance_config[$field] === '' || $instance_config[$field] === null) {
            continue;
        }
        $conf_content .= $conf_key . ' = ' . amneziawg_conf_value($instance_config[$field]) . "\n";
    }
    
    if (!empty($instance_config['userland']) && $instance_config['userland'] == '1') {
        $conf_content .= "UserLand = true\n";
    }
    
    $conf_content .= "\n[Peer]\n";
    
    if (!empty($instance_config['peer_public_key'])) {
        $conf_content .= "PublicKey = {$instance_config['peer_public_key']}\n";
    }
    
    if (!empty($instance_config['peer_preshared_key'])) {
        $conf_content .= "PresharedKey = {$instance_config['peer_preshared_key']}\n";
    }
    
    if (!empty($instance_config['peer_allowed_ips'])) {
        $conf_content .= 'AllowedIPs = ' . amneziawg_conf_value($instance_config['peer_allowed_ips']) . "\n";
    }
    
    if (!empty($instance_config['peer_endpoint'])) {
        $conf_content .= "Endpoint = {$instance_config['peer_endpoint']}\n";
    }
    
    if (!empty($instance_config['peer_persistent_keepalive'])) {
        $conf_content .= "PersistentKeepalive = {$instance_config['peer_persistent_keepalive']}\n";
    }
    
    if (!empty($instance_config['peer_routes'])) {
        $conf_content .= "Routes = {$instance_config['peer_routes']}\n";
    }
    
    return $conf_content;
}

/**
 * Start AmneziaWG instance
 */
function amneziawg_start_instance($instance_uuid, $instance_config)
{
    $instance_number = $instance_config['instance'] ?? '0';
    $interface = get_amneziawg_interface($instance_number);
    
    // Quick check if interface already exists
    if (does_interface_exist($interface)) {
        return "Interface $interface is already running";
    }
    
    $module_error = amneziawg_ensure_module();
    if ($module_error !== '') {
        return "Failed to load if_amn for $interface: $module_error";
    }
    
    // Generate and write configuration
    $conf_content = generate_amneziawg_config($instance_uuid, $instance_config);
    $conf_file = "/usr/local/etc/amnezia/{$interface}.conf";
    
    // Create directory if it doesn't exist
    if (!is_dir("/usr/local/etc/amnezia")) {
        mkdir("/usr/local/etc/amnezia", 0700, true);
    }
    
    file_put_contents($conf_file, $conf_content);
    chmod($conf_file, 0600);
    
    // Apply configuration using awg-quick with timeout
    $command = "/usr/local/bin/awg-quick up $interface";
    $log = '';
    $result = exec_with_timeout($command, 30, $log);
    
    if ($result) {
        exec('/sbin/ifconfig ' . escapeshellarg($interface) . ' group amneziawg');
        amneziawg_install_gateway_route($interface);
        return "Interface $interface started successfully";
    }

    return "Failed to start interface $interface" . ($log !== '' ? ": $log" : '');
}

/**
 * Stop AmneziaWG instance
 */
function amneziawg_stop_instance($instance_uuid, $instance_config)
{
    $instance_number = $instance_config['instance'] ?? '0';
    $interface = get_amneziawg_interface($instance_number);
    
    if (!does_interface_exist($interface)) {
        return "Interface $interface is not running";
    }
    
    // Stop interface using awg-quick with timeout
    $command = "/usr/local/bin/awg-quick down $interface";
    $result = exec_with_timeout($command, 15);
    
    if ($result) {
        // Remove configuration file after stopping
        $conf_file = "/usr/local/etc/amnezia/{$interface}.conf";
        if (file_exists($conf_file)) {
            unlink($conf_file);
        }
        return "Interface $interface stopped successfully";
    } else {
        return "Failed to stop interface $interface";
    }
}

/**
 * Remove AmneziaWG instance configuration file
 */
function amneziawg_remove_instance_config($instance_uuid, $instance_config)
{
    $instance_number = $instance_config['instance'] ?? '0';
    $interface = get_amneziawg_interface($instance_number);
    $conf_file = "/usr/local/etc/amnezia/{$interface}.conf";
    
    // Stop the instance first if it's running
    if (does_interface_exist($interface)) {
        amneziawg_stop_instance($instance_uuid, $instance_config);
    }
    
    // Remove configuration file
    if (file_exists($conf_file)) {
        unlink($conf_file);
    }
    
    return "Instance $interface configuration removed";
}

/**
 * Restart AmneziaWG instance with new configuration
 */
function amneziawg_restart_instance_with_config($instance_uuid, $instance_config)
{
    $instance_number = $instance_config['instance'] ?? '0';
    $interface = get_amneziawg_interface($instance_number);
    

    
    // Stop the instance first
    $stop_result = amneziawg_stop_instance($instance_uuid, $instance_config);
    
    // Wait a moment
    sleep(1);
    
    $module_error = amneziawg_ensure_module();
    if ($module_error !== '') {
        return "Failed to load if_amn for $interface: $module_error";
    }
    
    // Generate and write new configuration
    $conf_content = generate_amneziawg_config($instance_uuid, $instance_config);
    $conf_file = "/usr/local/etc/amnezia/{$interface}.conf";
    
    // Create directory if it doesn't exist
    if (!is_dir("/usr/local/etc/amnezia")) {
        mkdir("/usr/local/etc/amnezia", 0700, true);
    }
    
    file_put_contents($conf_file, $conf_content);
    chmod($conf_file, 0600);
    
    // Start the interface with new config
    $command = "/usr/local/bin/awg-quick up $interface";
    $log = '';
    $result = exec_with_timeout($command, 30, $log);
    
    if ($result) {
        exec('/sbin/ifconfig ' . escapeshellarg($interface) . ' group amneziawg');
        amneziawg_install_gateway_route($interface);
        return "Interface $interface restarted successfully with new config";
    }

    return "Failed to restart interface $interface" . ($log !== '' ? ": $log" : '');
}



/**
 * Reconfigure AmneziaWG with optional specific instance UUID
 */
function amneziawg_reconfigure($specific_uuid = null)
{
    if (!is_amneziawg_enabled()) {
        return false;
    }
    
    $instances = get_amneziawg_instances_config();
    
    $success = true;
    
    if ($specific_uuid) {
        // Only restart the specific instance
        if (isset($instances[$specific_uuid])) {
            $instance_config = $instances[$specific_uuid];
            $enabled = (string)($instance_config['enabled'] ?? '0');
            $instance_number = $instance_config['instance'] ?? '0';
            $interface = get_amneziawg_interface($instance_number);
            
            if ($enabled === '1') {
                $result = amneziawg_restart_instance_with_config($specific_uuid, $instance_config);
                
                if ($result !== "Interface " . $interface . " restarted successfully with new config") {
                    $success = false;
                }
            } else {
                $result = amneziawg_stop_instance($specific_uuid, $instance_config);
            }
        } else {
            $success = false;
        }
    } else {
        // Restart all instances (original behavior)
        foreach ($instances as $uuid => $instance_config) {
            $enabled = (string)($instance_config['enabled'] ?? '0');
            $instance_number = $instance_config['instance'] ?? '0';
            $interface = get_amneziawg_interface($instance_number);
            

            
            if ($enabled === '1') {
                $result = amneziawg_start_instance($uuid, $instance_config);
                
                if ($result !== "Interface " . $interface . " started successfully" && 
                    $result !== "Interface " . $interface . " is already running") {
                    $success = false;
                }
            } else {
                $result = amneziawg_stop_instance($uuid, $instance_config);
            }
        }
    }
    
    return $success;
}

/**
 * Start all AmneziaWG instances
 */
function amneziawg_start()
{
    if (!is_amneziawg_enabled()) {
        return false;
    }
    
    $instances = get_amneziawg_instances_config();
    
    $success = true;
    
    foreach ($instances as $uuid => $instance_config) {
        $enabled = (string)($instance_config['enabled'] ?? '0');
        $instance_number = $instance_config['instance'] ?? '0';
        $interface = get_amneziawg_interface($instance_number);
        
        if ($enabled === '1') {
            $result = amneziawg_start_instance($uuid, $instance_config);
            
            if ($result !== "Interface " . $interface . " started successfully") {
                $success = false;
            }
        } else {
            $result = amneziawg_stop_instance($uuid, $instance_config);
        }
    }
    
    return $success;
}

/**
 * Stop all AmneziaWG instances
 */
function amneziawg_stop()
{
    $instances = get_amneziawg_instances_config();
    
    foreach ($instances as $uuid => $instance_config) {
        amneziawg_stop_instance($uuid, $instance_config);
    }
    
    return true;
}

/**
 * Get AmneziaWG status
 */
function amneziawg_status()
{
    if (!is_amneziawg_enabled()) {
        return "disabled";
    }
    
    $instances = get_amneziawg_instances_config();
    $running_count = 0;
    $total_count = 0;
    
    foreach ($instances as $uuid => $instance_config) {
        if ((string)$instance_config['enabled'] == '1') {
            $total_count++;
            $instance_number = $instance_config['instance'] ?? '0';
            $interface = get_amneziawg_interface($instance_number);
            
            if (does_interface_exist($interface)) {
                $running_count++;
            }
        }
    }
    
    if ($total_count == 0) {
        return "no_instances";
    } elseif ($running_count == $total_count) {
        return "running";
    } elseif ($running_count > 0) {
        return "partially_running";
    } else {
        return "stopped";
    }
}

/**
 * Generate keypair for AmneziaWG
 */
function amneziawg_gen_keypair()
{
    // Generate private key using awg genkey
    $private_key = shell_exec('/usr/local/bin/awg genkey');
    
    if (!$private_key) {
        return ['status' => 'failed', 'error' => 'Failed to generate private key'];
    }
    
    $private_key = trim($private_key);
    
    // Generate public key from private key using awg pubkey
    $public_key = shell_exec("echo '$private_key' | /usr/local/bin/awg pubkey");
    
    if (!$public_key) {
        return ['status' => 'failed', 'error' => 'Failed to generate public key'];
    }
    
    $public_key = trim($public_key);
    
    if (!empty($private_key) && !empty($public_key)) {
        return ['status' => 'ok', 'privkey' => $private_key, 'pubkey' => $public_key];
    }
    
    return ['status' => 'failed', 'error' => 'Invalid keypair'];
}

// Main execution
if (php_sapi_name() === 'cli') {
    $action = $argv[1] ?? '';

switch ($action) {
        case 'start':
            $result = amneziawg_start();
            echo $result ? "AmneziaWG started successfully\n" : "Failed to start AmneziaWG\n";
            exit($result ? 0 : 1);
            
        case 'stop':
            $result = amneziawg_stop();
            echo $result ? "AmneziaWG stopped successfully\n" : "Failed to stop AmneziaWG\n";
            exit($result ? 0 : 1);
            
        case 'restart':
            amneziawg_stop();
            sleep(1);
            $result = amneziawg_start();
            echo $result ? "AmneziaWG restarted successfully\n" : "Failed to restart AmneziaWG\n";
            exit($result ? 0 : 1);
            


            
    case 'status':
        echo amneziawg_status();
        break;
            
        case 'reconfigure':
            $specific_uuid = $argv[2] ?? null;
            
        if (is_amneziawg_enabled()) {
                $result = amneziawg_reconfigure($specific_uuid);
                echo $result ? "AmneziaWG reconfigured and started successfully\n" : "Failed to reconfigure AmneziaWG\n";
                exit($result ? 0 : 1);
        } else {
                $result = amneziawg_stop();
                echo $result ? "AmneziaWG reconfigured and stopped successfully\n" : "Failed to reconfigure AmneziaWG\n";
                exit($result ? 0 : 1);
        }
        break;
            
        case 'remove_instance':
            $instance_uuid = $argv[2] ?? null;
            if ($instance_uuid) {
                $instances = get_amneziawg_instances_config();
                if (isset($instances[$instance_uuid])) {
                    $result = amneziawg_remove_instance_config($instance_uuid, $instances[$instance_uuid]);
                    echo $result . "\n";
                    exit(0);
                } else {
                    echo "Instance not found\n";
                    exit(1);
                }
            } else {
                echo "Instance UUID required\n";
                exit(1);
            }
            break;
            
        case 'gen_keypair':
            $keypair = amneziawg_gen_keypair();
            echo json_encode($keypair);
            break;
            
        case 'show':
            // Use the Python script for detailed status
            $command = '/usr/local/opnsense/scripts/AmneziaWG/awg_show.py';
            $output = shell_exec($command);
            if ($output) {
                echo $output;
            } else {
                echo json_encode(['records' => [], 'status' => 'failed', 'error' => 'Failed to execute awg_show.py']);
            }
            break;
            
    default:
            echo "Unknown action: $action\n";
        exit(1);
    }
}
