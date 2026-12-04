<?php

/**
 * @license GPL-3.0-or-later
 */

namespace GlpiPlugin\Glpiupdater;

use GLPIKey;
use RuntimeException;

/**
 * Minimal cURL based HTTP client honoring the GLPI proxy configuration.
 * (Works the same on GLPI 11 and 12, whose internal HTTP helpers differ.)
 */
final class Http
{
    private const USER_AGENT = 'glpiupdater/' . PLUGIN_GLPIUPDATER_VERSION;

    public static function getJson(string $url): array
    {
        $ch = self::init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            'Accept: application/vnd.github+json',
            'X-GitHub-Api-Version: 2022-11-28',
        ]);
        $body = curl_exec($ch);
        self::assertSuccess($ch, $body, $url);
        curl_close($ch);

        $data = json_decode((string) $body, true);
        if (!is_array($data)) {
            throw new RuntimeException(sprintf('Invalid JSON returned by %s', $url));
        }
        return $data;
    }

    public static function download(string $url, string $destination): void
    {
        $tmp = $destination . '.part';
        $fh  = fopen($tmp, 'wb');
        if ($fh === false) {
            throw new RuntimeException(sprintf('Unable to write %s', $tmp));
        }
        $ch = self::init($url);
        curl_setopt($ch, CURLOPT_FILE, $fh);
        curl_setopt($ch, CURLOPT_TIMEOUT, 900);
        $ok = curl_exec($ch);
        fclose($fh);
        try {
            self::assertSuccess($ch, $ok, $url);
        } catch (RuntimeException $e) {
            @unlink($tmp);
            throw $e;
        } finally {
            curl_close($ch);
        }
        if (!rename($tmp, $destination)) {
            throw new RuntimeException(sprintf('Unable to move %s to %s', $tmp, $destination));
        }
    }

    /**
     * @return \CurlHandle
     */
    private static function init(string $url)
    {
        global $CFG_GLPI;

        if (!preg_match('#^https://#', $url)) {
            throw new RuntimeException('Only HTTPS URLs are allowed.');
        }

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 5,
            CURLOPT_PROTOCOLS      => CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_CONNECTTIMEOUT => 20,
            CURLOPT_TIMEOUT        => 60,
            CURLOPT_USERAGENT      => self::USER_AGENT,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);

        if (!empty($CFG_GLPI['proxy_name'])) {
            curl_setopt($ch, CURLOPT_PROXY, $CFG_GLPI['proxy_name']);
            if (!empty($CFG_GLPI['proxy_port'])) {
                curl_setopt($ch, CURLOPT_PROXYPORT, (int) $CFG_GLPI['proxy_port']);
            }
            if (!empty($CFG_GLPI['proxy_user'])) {
                $password = (string) ((new GLPIKey())->decrypt($CFG_GLPI['proxy_passwd'] ?? '') ?: '');
                curl_setopt($ch, CURLOPT_PROXYUSERPWD, $CFG_GLPI['proxy_user'] . ':' . $password);
            }
        }

        return $ch;
    }

    private static function assertSuccess($ch, $result, string $url): void
    {
        if ($result === false) {
            throw new RuntimeException(sprintf('Request to %s failed: %s', $url, curl_error($ch)));
        }
        $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        if ($code >= 400) {
            throw new RuntimeException(sprintf('Request to %s failed with HTTP %d', $url, $code));
        }
    }
}
