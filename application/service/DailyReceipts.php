<?php
namespace app\service;

use DateTimeImmutable;
use think\Db;

class DailyReceipts
{
    public static function recent(DateTimeImmutable $today)
    {
        $firstDay = $today->modify('-6 days')->getTimestamp();
        $nextDay = $today->modify('+1 day')->getTimestamp();

        $days = [];
        for ($day = $today; $day->getTimestamp() >= $firstDay; $day = $day->modify('-1 day')) {
            $days[$day->format('Y-m-d')] = [
                'orderAmount' => 0,
                'transferAmount' => 0,
                'wechatAmount' => 0,
                'alipayAmount' => 0,
            ];
        }

        $receipts = Db::name('pay_order')
            ->field('order_id, pay_date, create_date, really_price, type')
            ->whereIn('state', [1, 2])
            ->where(function ($query) use ($firstDay, $nextDay) {
                $query->where(function ($paidOrder) use ($firstDay, $nextDay) {
                    $paidOrder->where('pay_date', '>=', $firstDay)
                        ->where('pay_date', '<', $nextDay);
                })->whereOr(function ($transfer) use ($firstDay, $nextDay) {
                    $transfer->where('order_id', '无订单转账')
                        ->where('pay_date', 0)
                        ->where('create_date', '>=', $firstDay)
                        ->where('create_date', '<', $nextDay);
                });
            })
            ->cursor();

        foreach ($receipts as $receipt) {
            $column = $receipt['order_id'] === '无订单转账' ? 'transferAmount' : 'orderAmount';
            $timestamp = $receipt['pay_date'] ?: $receipt['create_date'];
            $date = $today->setTimestamp($timestamp)->format('Y-m-d');
            $amount = (int) round($receipt['really_price'] * 100);
            $days[$date][$column] += $amount;

            $type = (int) $receipt['type'];
            if ($type === 1) {
                $days[$date]['wechatAmount'] += $amount;
            } elseif ($type === 2) {
                $days[$date]['alipayAmount'] += $amount;
            }
        }

        $rows = [];
        foreach ($days as $date => $amounts) {
            $rows[] = [
                'date' => $date,
                'orderAmount' => number_format($amounts['orderAmount'] / 100, 2, '.', ''),
                'transferAmount' => number_format($amounts['transferAmount'] / 100, 2, '.', ''),
                'wechatAmount' => number_format($amounts['wechatAmount'] / 100, 2, '.', ''),
                'alipayAmount' => number_format($amounts['alipayAmount'] / 100, 2, '.', ''),
                'total' => number_format(($amounts['orderAmount'] + $amounts['transferAmount']) / 100, 2, '.', ''),
            ];
        }

        return $rows;
    }
}
