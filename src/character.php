<?php
// サイトがしゃべるキャラのセリフ（設計書 3章）。最初は決まったセリフにする。
// あとでAIのAPIにつなぐときは、この関数の中身だけを入れかえればよい。
declare(strict_types=1);

/**
 * @param string  $state 'ok' / 'slow' / 'watch' / 'fail' / 'unknown'
 * @param ?string $grade 最新の判定（A〜E。まだなければ null）
 * @param ?int    $certDays 証明書の期限までの日数（分からなければ null）
 */
function character_line(string $state, ?string $grade, ?int $certDays = null): string
{
    if ($state === 'fail') {
        return 'さっきから息ができない…（つながらないよ）';
    }
    if ($certDays !== null && $certDays < 0) {
        return '証明書が切れちゃった…みんなに「危ない」って言われてる…';
    }
    if ($certDays !== null && $certDays <= 7) {
        return "証明書があと{$certDays}日で切れちゃう…";
    }
    if ($state === 'slow') {
        return 'なんだか体が重い…（表示が遅いよ）';
    }
    if ($state === 'watch') {
        return 'さっき一瞬くらっとした…。様子を見てるよ';
    }
    if ($state === 'unknown') {
        return 'はじめまして！これから見守ってね';
    }
    return match ($grade) {
        'A'      => '今日も元気！ピカピカだよ',
        'B'      => '元気だよ。ちょっとだけ気になるところがあるかも',
        'C'      => '動いてはいるけど、直してほしいところがあるな…',
        'D', 'E' => '動いてるけど、体のあちこちが心配…直し方を見てほしいな',
        default  => '動いてるよ。健康診断はこれからだよ',
    };
}

/** 状態の表示（記号と言葉） */
function state_label(string $state): string
{
    return [
        'ok'      => '🟢 正常',
        'slow'    => '🟡 遅い',
        'watch'   => '🟡 様子見',
        'fail'    => '🔴 異常',
        'unknown' => '⚪ まだ結果なし',
    ][$state] ?? $state;
}
