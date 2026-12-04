<?php

/**
 * Quick start: pick a pack, show its price and the player name, buy, wait.
 *
 *   SHOP2TOPUP_API_KEY=<keyId>.<secret> php examples/quickstart.php "free fire" 123456789
 *
 * Spends real wallet money. Run it on your server only.
 */

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use Shop2Topup\Client;
use Shop2Topup\Model\Pack;
use Shop2Topup\Shop2TopupException;

$search = $argv[1] ?? 'free fire';
$playerId = $argv[2] ?? '123456789';

$s2t = new Client(getenv('SHOP2TOPUP_API_KEY'));

try {
    $packs = $s2t->catalog->find($search);
    if ($packs === []) {
        fwrite(STDERR, "No pack matches \"{$search}\".\n");
        exit(1);
    }
    $pack = $packs[0];

    // The exact price to show your buyer and to send back as expectedPrice (a string, never a float).
    $price = $s2t->catalog->price($pack->id);
    echo "{$pack->name}: {$price->price} USD\n";

    $fields = [];
    if ($pack->type === Pack::TYPE_TOPUP) {
        // Build your form from catalog->fields(); here only player_id is filled.
        foreach ($s2t->catalog->fields($pack->categoryId) as $field) {
            echo "field {$field->name} ({$field->type})\n";
        }
        $player = $s2t->players->check(packId: $pack->id, playerId: $playerId);
        if ($player->needed) {
            echo "Player: {$player->playerName}\n";   // the buyer confirms this name before paying
        }
        $fields = ['player_id' => $playerId];
    }

    // Make the order id and save it in your database BEFORE buying; reuse it on any retry.
    $orderId = Client::newOrderId();

    $order = $s2t->orders->buy(
        orderId: $orderId,
        packId: $pack->id,
        quantity: 1,
        expectedPrice: $price->price,
        fields: $fields,
    );
    echo "Order {$order->id}: {$order->status}" . ($order->alreadyExisted ? ' (already existed)' : '') . "\n";

    $done = $s2t->orders->wait($order->id);
    echo "Final: {$done->status}, charged {$done->charged} USD\n";
    foreach ($done->codes as $code) {
        echo "Code: {$code->code}\n";   // gift cards: treat like cash
    }
} catch (Shop2TopupException $e) {
    fwrite(STDERR, "[{$e->code}] action {$e->action}: {$e->getMessage()}\n");
    if ($e->orderMayExist()) {
        fwrite(STDERR, "The order may exist: check it with orders->get() or retry buy() with the SAME orderId.\n");
    }
    exit(1);
}
