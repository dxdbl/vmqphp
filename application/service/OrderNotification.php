<?php
namespace app\service;

class OrderNotification
{
    public static function send(array $order, $key)
    {
        if (!is_string($key) || $key === '') {
            return false;
        }

        $parameters = array(
            'payId' => $order['pay_id'],
            'param' => (string) $order['param'],
            'type' => $order['type'],
            'price' => $order['price'],
            'reallyPrice' => $order['really_price'],
        );
        $parameters['sign'] = md5(implode('', $parameters) . $key);

        return PublicHttp::get($order['notify_url'], $parameters);
    }
}
