<?php
/* webui-links: reads settings and the Nginx Proxy Manager proxy host files.
 * NPM's files are only read, never written.
 */

function webui_links_cfg() {
  $cfg = @parse_ini_file('/usr/local/emhttp/plugins/webui-links/default.cfg') ?: [];
  $user = '/boot/config/plugins/webui-links/webui-links.cfg';
  if (is_file($user)) $cfg = array_merge($cfg, @parse_ini_file($user) ?: []);
  return $cfg;
}

// Map of "forward-host:forward-port" => "https://first-domain" for every NPM proxy host.
// Proxy hosts that forward to a container name or a Docker network IP are also added as
// "container:name:port", see webui_links_add_containers().
function webui_links_map($dir, $containers = null) {
  $map = [];
  if (!$dir || !is_dir($dir)) return $map;
  $files = glob(rtrim($dir, '/').'/*.conf') ?: [];
  natsort($files);
  $targets = [];
  foreach ($files as $file) {
    $conf = @file_get_contents($file);
    if ($conf === false) continue;
    if (!preg_match('/^\s*server_name\s+([^;]+);/m', $conf, $name)) continue;
    if (!preg_match('/set \$server\s+"?([^";\s]+)"?\s*;/', $conf, $server)) continue;
    if (!preg_match('/set \$port\s+(\d+)\s*;/', $conf, $port)) continue;
    $domain = preg_split('/\s+/', trim($name[1]))[0];
    $scheme = preg_match('/^\s*listen\s+(\[::\]:)?443\b/m', $conf) ? 'https' : 'http';
    $key = strtolower($server[1]).':'.$port[1];
    if (!isset($map[$key])) $map[$key] = "$scheme://$domain";
    $targets[] = [strtolower($server[1]), (int)$port[1], "$scheme://$domain"];
  }
  if ($targets) webui_links_add_containers($map, $targets, $containers ?? webui_links_containers());
  return $map;
}

// Running containers as the Docker API lists them (GET /containers/json), or [] when Docker is not running.
function webui_links_containers() {
  $sock = '/var/run/docker.sock';
  if (!file_exists($sock) || !function_exists('curl_init')) return [];
  $ch = curl_init('http://localhost/containers/json');
  curl_setopt_array($ch, [CURLOPT_UNIX_SOCKET_PATH => $sock, CURLOPT_RETURNTRANSFER => true,
                          CURLOPT_CONNECTTIMEOUT => 1, CURLOPT_TIMEOUT => 2]);
  $json = curl_exec($ch);
  $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
  curl_close($ch);
  $list = ($json !== false && $code == 200) ? json_decode($json, true) : null;
  return is_array($list) ? $list : [];
}

// A proxy host that forwards to a container by name or Docker network IP is added as
// "container:<name>:<port>" with the port the container's WebUI address uses for it: the host port published
// for the forwarded container port, or the container port itself when it is not published.
// js/webui-links.js looks these up by the container name of the menu.
function webui_links_add_containers(&$map, $targets, $containers) {
  $byTarget = [];
  foreach ($containers as $ct) {
    $name = ltrim($ct['Names'][0] ?? '', '/');
    if ($name === '') continue;
    $ids = [strtolower($name)];
    foreach ($ct['NetworkSettings']['Networks'] ?? [] as $net) {
      if (!empty($net['IPAddress'])) $ids[] = $net['IPAddress'];
    }
    foreach ($ids as $id) if (!isset($byTarget[$id])) $byTarget[$id] = $ct + ['webuiLinksName' => strtolower($name)];
  }
  foreach ($targets as [$host, $port, $url]) {
    $ct = $byTarget[$host] ?? null;
    if (!$ct) continue;
    // A published container port is opened on its host port; an unpublished one on the container's own IP.
    $ports = [];
    foreach ($ct['Ports'] ?? [] as $p) {
      if ((int)($p['PrivatePort'] ?? 0) === $port && !empty($p['PublicPort'])) $ports[] = (int)$p['PublicPort'];
    }
    if (!$ports) $ports = [$port];
    foreach (array_unique($ports) as $p) {
      $key = "container:{$ct['webuiLinksName']}:$p";
      if (!isset($map[$key])) $map[$key] = $url;
    }
  }
}
?>
