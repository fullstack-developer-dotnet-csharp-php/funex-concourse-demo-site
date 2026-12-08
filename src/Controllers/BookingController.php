<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Api\ApiException;
use App\Payments\Gateway;
use App\Services\Concourse;
use App\Support\Config;
use App\Support\Csrf;
use App\Support\NotFoundException;
use App\Support\Response;
use RuntimeException;

final class BookingController
{
    public function __construct(private Concourse $api, private Gateway $gateway)
    {
    }

    public function book(string $attractionId, string $productId): Response
    {
        Csrf::verify();
        if (preg_match('/^[0-9a-f]{24}$/', $attractionId) !== 1 || preg_match('/^[0-9a-f]{24}$/', $productId) !== 1) {
            throw new NotFoundException('Unknown id.');
        }
        $product = $this->api->product($productId);
        $quantities = array_map('intval', (array) ($_POST['qty'] ?? []));
        $guest = (array) ($_POST['guest'] ?? []);
        $idempotencyKey = input($_POST, 'idempotencyKey');

        if ($idempotencyKey === '') {
            throw new RuntimeException('Missing idempotency key.');
        }
        if (\App\Support\Legal::available() !== [] && input($_POST, 'agree') !== '1') {
            throw new RuntimeException('Please accept the policies linked above the Book button to continue.');
        }
        if (trim((string) ($guest['first'] ?? '')) === '' || trim((string) ($guest['last'] ?? '')) === '') {
            throw new RuntimeException('Guest first and last name are required.');
        }

        $guestPhone = trim((string) ($guest['phone'] ?? ''));
        if ($guestPhone !== '' && trim((string) ($_POST['answers']['guest_phone'] ?? '')) === '') {
            foreach ($product->offers as $o) {
                foreach ($o->travellerFields as $f) {
                    if (($f['field'] ?? '') === 'phone' && ($f['per'] ?? '') === 'booking' && (int) ($quantities[$o->offerId] ?? 0) > 0) {
                        $_POST['answers']['guest_phone'] = $guestPhone;
                    }
                }
            }
        }

        $lines = [];
        $travellers = [];
        $answers = [];
        $missing = [];
        $lineIndex = 0;
        $travellerNumber = 0;
        $byId = [];
        foreach ($product->offers as $offer) {
            $byId[$offer->offerId] = $offer;
        }
        foreach ($quantities as $offerId => $qty) {
            if ($qty < 1) {
                continue;
            }
            if (!isset($byId[$offerId])) {
                throw new RuntimeException('Unknown offer: ' . $offerId);
            }
            $offer = $byId[$offerId];
            $lineIndex++;
            $lines[] = ['offerId' => (string) $offerId, 'quantity' => $qty];
            $perTravellerFields = array_filter($offer->travellerFields, static fn(array $f) => ($f['per'] ?? 'traveller') === 'traveller');
            $perTravellerQuestions = array_filter($offer->questions, static fn(array $q) => ($q['per'] ?? 'booking') === 'traveller');
            for ($num = 1; $num <= $qty; $num++) {
                $travellerNumber++;
                $row = ['line' => $lineIndex, 'num' => $num];
                foreach ((array) ($_POST['traveller'][$offerId][$num] ?? []) as $field => $value) {
                    if (trim((string) $value) !== '') {
                        $row[(string) $field] = trim((string) $value);
                    }
                }
                foreach ($perTravellerFields as $f) {
                    if (!empty($f['required']) && trim((string) ($row[$f['field']] ?? '')) === '') {
                        $missing[] = $offer->label . ' traveller ' . $num . ': ' . ($f['field'] ?? 'field');
                    }
                }
                if (count($row) > 2) {
                    $travellers[] = $row;
                }
                foreach ((array) ($_POST['tanswers'][$offerId][$num] ?? []) as $key => $value) {
                    if (trim((string) $value) !== '') {
                        $unit = trim((string) ($_POST['tanswers_unit'][$offerId][$num][$key] ?? ''));
                        $answers[] = array_filter(['key' => (string) $key, 'value' => trim((string) $value), 'travellerNum' => $travellerNumber, 'unit' => $unit], static fn($v) => $v !== '');
                    }
                }
                foreach ($perTravellerQuestions as $q) {
                    if (!empty($q['required']) && trim((string) ($_POST['tanswers'][$offerId][$num][$q['key']] ?? '')) === '') {
                        $missing[] = $offer->label . ' traveller ' . $num . ': ' . ($q['label'] ?? $q['key']);
                    }
                }
            }
        }
        if ($lines === []) {
            throw new RuntimeException('Select at least one ticket.');
        }
        foreach ((array) ($_POST['answers'] ?? []) as $key => $value) {
            if (trim((string) $value) !== '') {
                $unit = trim((string) ($_POST['answers_unit'][$key] ?? ''));
                $answers[] = array_filter(['key' => (string) $key, 'value' => trim((string) $value), 'unit' => $unit], static fn($v) => $v !== '');
            }
        }
        foreach ($byId as $offerId => $offer) {
            if ((int) ($quantities[$offerId] ?? 0) < 1) {
                continue;
            }
            foreach ($offer->travellerFields as $f) {
                if (($f['per'] ?? 'traveller') !== 'booking' || empty($f['required'])) {
                    continue;
                }
                $field = $f['field'] ?? '';
                if (in_array($field, ['firstName', 'lastName', 'email'], true)) {
                    continue;
                }
                $key = $field === 'phone' ? 'guest_phone' : 'guest_dob';
                if (trim((string) ($_POST['answers'][$key] ?? '')) === '') {
                    $missing[] = $offer->label . ': ' . $field;
                }
            }
            foreach ($offer->questions as $q) {
                if (($q['per'] ?? 'booking') !== 'booking' || empty($q['required'])) {
                    continue;
                }
                if (trim((string) ($_POST['answers'][$q['key']] ?? '')) === '') {
                    $missing[] = $offer->label . ': ' . ($q['label'] ?? $q['key']);
                }
            }
        }
        if ($missing !== []) {
            throw new RuntimeException('Please fill in all required fields: ' . implode(', ', $missing) . '.');
        }

        $body = [
            'lines' => $lines,
            'guest' => array_filter(['first' => trim((string) $guest['first']), 'last' => trim((string) $guest['last']), 'email' => trim((string) ($guest['email'] ?? ''))], static fn($v) => $v !== ''),
            'partnerOrderRef' => Config::string('api.certification_id') ?: 'WEB-' . substr($idempotencyKey, 0, 12),
        ];
        $eventKey = input($_POST, 'eventKey');
        if ($eventKey !== '') {
            $body['eventKey'] = $eventKey;
        }
        if ($travellers !== []) {
            $body['travellers'] = $travellers;
        }
        if ($answers !== []) {
            $body['answers'] = $answers;
        }

        if ($this->gateway->enabled()) {
            $first = trim((string) $guest['first']);
            $last = trim((string) $guest['last']);
            $email = trim((string) ($guest['email'] ?? ''));
            $rawPhone = trim((string) ($guest['phone'] ?? ''));
            $phone = (str_starts_with($rawPhone, '+') ? '+' : '') . (preg_replace('/[^\d]/', '', $rawPhone) ?? '');
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                throw new RuntimeException('A valid email address is required to pay.');
            }
            if (strlen(ltrim($phone, '+')) < 10 || strlen(ltrim($phone, '+')) > 15) {
                throw new RuntimeException('A valid phone number (10 to 15 digits) is required to pay.');
            }
            $paid = array_filter($quantities, static fn(int $q) => $q > 0);
            $ref = $this->gateway->checkout()->start($attractionId, $product, $body, $paid, ['first' => $first, 'last' => $last, 'email' => $email, 'phone' => $phone], $eventKey, input($_POST, 'visitDate'));
            return Response::redirect('/pay/checkout/' . rawurlencode($ref));
        }

        try {
            $order = $this->api->purchase($attractionId, $productId, $body, $idempotencyKey);
        } catch (ApiException $e) {
            if ($e->errorCode === 'SOLD_OUT') {
                $this->refreshAvailability($attractionId, $productId, input($_POST, 'visitDate'));
            }
            throw $e;
        }
        return Response::redirect('/orders/' . rawurlencode($order->orderNumber));
    }

    private function refreshAvailability(string $attractionId, string $productId, string $visitDate): void
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $visitDate) === 1) {
            $this->api->availability($attractionId, $productId, $visitDate, $visitDate, true);
        }
    }
}
