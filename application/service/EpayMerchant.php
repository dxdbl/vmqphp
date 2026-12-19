<?php
namespace app\service;

class EpayMerchant
{
    public static function source(array $order, $key)
    {
        $source = array('epay_merchant_id' => null, 'epay_merchant_email' => null);
        $param = isset($order['param']) ? $order['param'] : null;
        if (!is_string($param) || !preg_match('/^epay_pid:([1-9][0-9]*)(?::(?:email_v1_([A-Za-z0-9_-]{39,162})|[A-Za-z0-9_-]{1,171}))?$/D', $param, $matches)) {
            return $source;
        }

        $source['epay_merchant_id'] = $matches[1];
        if (isset($matches[2], $order['pay_id'])) {
            $source['epay_merchant_email'] = self::decryptEmail($matches[2], $matches[1], $order['pay_id'], $key);
        }
        return $source;
    }

    private static function decryptEmail($encoded, $merchantId, $payId, $key)
    {
        if (PHP_VERSION_ID < 70100 || !is_string($key) || $key === '' || !function_exists('openssl_decrypt')
            || !in_array('aes-256-gcm', openssl_get_cipher_methods(), true)) {
            return null;
        }

        $payload = base64_decode(strtr($encoded, '-_', '+/'), true);
        if ($payload === false || strlen($payload) <= 28) {
            return null;
        }

        $email = openssl_decrypt(
            substr($payload, 28),
            'aes-256-gcm',
            hash_hmac('sha256', 'vmq:epay-email:v1', $key, true),
            OPENSSL_RAW_DATA,
            substr($payload, 0, 12),
            substr($payload, 12, 16),
            'epay_pid:' . $merchantId . ':email_v1_' . $payId
        );

        return $email !== false && filter_var($email, FILTER_VALIDATE_EMAIL) !== false ? $email : null;
    }
}
