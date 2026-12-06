<?php
namespace app\service;

use think\facade\Session;

class LoginProtection
{
    const WINDOW = 300;
    const LOGIN_LIMIT = 5;
    const CAPTCHA_LIMIT = 30;
    const CAPTCHA_TTL = 180;
    const CAPTCHA_SESSION_KEY = 'admin_login_captcha';

    // Returns a retry delay in seconds, zero on success, or null if storage fails.
    public static function throttle($ip, $captcha = false)
    {
        $address = @inet_pton($ip);
        if ($address === false) {
            return null;
        }
        // Count IPv4-mapped clients as IPv4 and group IPv6 clients by /64.
        if (substr($address, 0, 12) === str_repeat("\0", 10) . "\xff\xff") {
            $address = substr($address, 12);
        } elseif (strlen($address) === 16) {
            $address = substr($address, 0, 8);
        }

        $key = hash('sha256', $address);
        $directory = app()->getRuntimePath() . 'login-throttle';
        if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
            return null;
        }

        $bucket = $captcha ? 'captcha-' : 'login-';
        $limit = $captcha ? self::CAPTCHA_LIMIT : self::LOGIN_LIMIT;
        $file = @fopen($directory . DIRECTORY_SEPARATOR . $bucket . substr($key, 0, 2), 'c+b');
        if ($file === false) {
            return null;
        }

        try {
            if (!flock($file, LOCK_EX)) {
                return null;
            }

            $now = time();
            $contents = stream_get_contents($file);
            $clients = $contents === '' ? array() : json_decode($contents, true);
            if (!is_array($clients)) {
                return null;
            }
            foreach ($clients as $client => $entry) {
                if ($entry['expires'] <= $now) {
                    unset($clients[$client]);
                }
            }

            if (!isset($clients[$key])) {
                $clients[$key] = array('count' => 0, 'expires' => $now + self::WINDOW);
            }
            if ($clients[$key]['count'] >= $limit) {
                return $clients[$key]['expires'] - $now;
            }

            ++$clients[$key]['count'];
            $updated = json_encode($clients);
            if (!rewind($file) || fwrite($file, $updated) !== strlen($updated)
                || !ftruncate($file, strlen($updated)) || !fflush($file)) {
                return null;
            }
            return 0;
        } finally {
            fclose($file);
        }
    }

    public static function captchaImage()
    {
        if (!function_exists('imagepng')) {
            return false;
        }

        if (function_exists('random_int')) {
            $number = random_int(0, 9999);
        } elseif (function_exists('openssl_random_pseudo_bytes')) {
            // Use a multiple of 10,000 to keep all four-digit codes equally likely.
            do {
                $bytes = openssl_random_pseudo_bytes(2, $strong);
                if ($bytes === false || !$strong) {
                    return false;
                }
                $number = unpack('nnumber', $bytes)['number'];
            } while ($number >= 60000);
            $number %= 10000;
        } else {
            return false;
        }

        $code = sprintf('%04d', $number);
        $image = imagecreatetruecolor(144, 46);
        if ($image === false) {
            return false;
        }

        $background = imagecolorallocate($image, 241, 245, 249);
        $ink = imagecolorallocate($image, 24, 41, 61);
        $noise = imagecolorallocate($image, 139, 159, 177);
        imagefill($image, 0, 0, $background);
        for ($i = 0; $i < strlen($code); ++$i) {
            imagestring($image, 5, 22 + $i * 30 + mt_rand(-2, 2), mt_rand(10, 20), $code[$i], $ink);
        }
        for ($i = 0; $i < 6; ++$i) {
            imageline($image, mt_rand(0, 143), mt_rand(0, 45), mt_rand(0, 143), mt_rand(0, 45), $noise);
        }

        ob_start();
        $encoded = imagepng($image);
        $png = ob_get_clean();
        imagedestroy($image);
        if (!$encoded) {
            return false;
        }

        Session::set(self::CAPTCHA_SESSION_KEY, array('code' => $code, 'expires' => time() + self::CAPTCHA_TTL));
        return $png;
    }

    public static function consumeCaptcha($answer)
    {
        $captcha = Session::get(self::CAPTCHA_SESSION_KEY);
        Session::delete(self::CAPTCHA_SESSION_KEY);

        $answer = is_string($answer) ? trim($answer) : '';
        return is_array($captcha) && $captcha['expires'] > time()
            && preg_match('/\A[0-9]{4}\z/', $answer) === 1 && hash_equals($captcha['code'], $answer);
    }
}
