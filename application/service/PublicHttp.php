<?php
namespace app\service;

class PublicHttp
{
    public static function get($url, array $parameters = array())
    {
        $parts = self::parse($url);
        if ($parts === false) {
            return false;
        }

        $host = $parts['host'];
        $address = trim($host, '[]');
        $resolve = array();
        if (filter_var($address, FILTER_VALIDATE_IP) !== false) {
            if (!self::isPublicAddress($address)) {
                return false;
            }
        } else {
            $records = @dns_get_record($host . '.', DNS_A | DNS_AAAA);
            $addresses = array();
            foreach ($records ?: array() as $record) {
                if ($record['type'] === 'A') {
                    $addresses[] = $record['ip'];
                } elseif ($record['type'] === 'AAAA') {
                    $addresses[] = $record['ipv6'];
                }
            }
            foreach ($addresses as $address) {
                if (!self::isPublicAddress($address)) {
                    return false;
                }
            }
            if (!$addresses) {
                return false;
            }

            // Pin cURL to an address from the validated DNS response.
            $address = $addresses[0];
            foreach ($addresses as $candidate) {
                if (strpos($candidate, ':') === false) {
                    $address = $candidate;
                    break;
                }
            }
            if (strpos($address, ':') !== false) {
                $address = '[' . $address . ']';
            }
            $resolve[] = $host . ':' . $parts['port'] . ':' . $address;
        }

        $target = $parts['scheme'] . '://' . $host . ':' . $parts['port'] . $parts['path'];
        if (isset($parts['query'])) {
            $target .= '?' . $parts['query'];
        }
        if ($parameters) {
            $target .= (isset($parts['query']) ? '&' : '?') . http_build_query($parameters, '', '&', PHP_QUERY_RFC3986);
        }

        $curl = curl_init();
        if ($curl === false) {
            return false;
        }
        $body = '';
        $configured = curl_setopt_array($curl, array(
            CURLOPT_URL => $target,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROXY => '',
            CURLOPT_RESOLVE => $resolve,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_ENCODING => '',
            CURLOPT_WRITEFUNCTION => function ($handle, $chunk) use (&$body) {
                $length = strlen($chunk);
                if (strlen($body) + $length > 65536) {
                    return 0;
                }
                $body .= $chunk;
                return $length;
            },
        ));
        $success = $configured && curl_exec($curl) === true;
        $status = curl_getinfo($curl, CURLINFO_HTTP_CODE);
        curl_close($curl);
        return $success && $status >= 200 && $status < 300 ? $body : false;
    }

    private static function parse($url)
    {
        if (!is_string($url) || preg_match('/[\x00-\x20\x7f]/', $url) || strpos($url, '\\') !== false) {
            return false;
        }
        $parts = parse_url($url);
        if (!isset($parts['scheme'], $parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }
        $scheme = strtolower($parts['scheme']);
        if (!in_array($scheme, array('http', 'https'), true)) {
            return false;
        }

        $host = strtolower($parts['host']);
        if (substr($host, -1) === '.') {
            $host = substr($host, 0, -1);
        }
        $address = trim($host, '[]');
        if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            if ($host !== '[' . $address . ']') {
                return false;
            }
        } elseif (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            // Require a DNS name with an alphabetic last label or a canonical IP literal.
            if (strlen($host) > 253 || substr($host, -6) === '.local'
                || !preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z](?:[a-z0-9-]{0,61}[a-z0-9])?$/D', $host)) {
                return false;
            }
        }
        $port = isset($parts['port']) ? $parts['port'] : ($scheme === 'https' ? 443 : 80);
        if ($port < 1 || $port > 65535) {
            return false;
        }
        $parts['scheme'] = $scheme;
        $parts['host'] = $host;
        $parts['port'] = $port;
        $parts['path'] = isset($parts['path']) ? $parts['path'] : '/';
        return $parts;
    }

    private static function isPublicAddress($address)
    {
        $packed = @inet_pton($address);
        if ($packed === false) {
            return false;
        }
        if (strlen($packed) === 4) {
            $blocked = array(
                '0.0.0.0' => 8, '10.0.0.0' => 8, '100.64.0.0' => 10, '127.0.0.0' => 8,
                '169.254.0.0' => 16, '172.16.0.0' => 12, '192.0.0.0' => 24, '192.0.2.0' => 24,
                '192.88.99.0' => 24, '192.168.0.0' => 16, '198.18.0.0' => 15, '198.51.100.0' => 24,
                '203.0.113.0' => 24, '224.0.0.0' => 4, '240.0.0.0' => 4,
            );
        } else {
            // Global unicast space excludes loopback, mapped IPv4, ULA and link-local addresses.
            if ((ord($packed[0]) & 0xe0) !== 0x20) {
                return false;
            }
            $blocked = array('2001::' => 23, '2001:db8::' => 32, '2002::' => 16, '3fff::' => 20);
        }

        foreach ($blocked as $network => $length) {
            $prefix = inet_pton($network);
            $bytes = (int) ($length / 8);
            $bits = $length % 8;
            if (substr($packed, 0, $bytes) === substr($prefix, 0, $bytes)
                && ($bits === 0 || ((ord($packed[$bytes]) ^ ord($prefix[$bytes])) >> (8 - $bits)) === 0)) {
                return false;
            }
        }
        return true;
    }
}
