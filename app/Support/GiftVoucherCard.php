<?php

namespace App\Support;

use App\Models\Voucher;
use GdImage;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class GiftVoucherCard
{
    public const BOOKING_URL = 'https://booking.wheelmasterdriving.com.au/';

    private const WIDTH = 1536;
    private const HEIGHT = 1024;
    private const MESSAGE_FILL_Y = 766;
    private const MESSAGE_LINE_HEIGHT = 34;
    private const MESSAGE_MAX_LINES = 36;

    public function details(Voucher $voucher): array
    {
        $package = $voucher->price;
        $minutes = $package?->lessonBundleTotalMinutes() ?? $package?->durationMinutes() ?? 0;
        $hours = intdiv($minutes, 60);
        $remainingMinutes = $minutes % 60;
        $recipient = trim((string) $voucher->recipient_name);

        return [
            'title' => trim((string) $package?->description) ?: '$'.number_format((float) $voucher->amount, 2).' AUD gift voucher',
            'duration' => implode(' ', array_filter([
                $hours ? $hours.' '.Str::plural('hour', $hours) : null,
                $remainingMinutes ? $remainingMinutes.' '.Str::plural('minute', $remainingMinutes) : null,
            ])),
            'recipient' => $recipient !== '' ? $recipient : 'For you',
            'sender' => (string) $voucher->buyer_name,
            'message' => trim((string) $voucher->message),
            'code' => (string) $voucher->code,
            'expiry' => $voucher->expires_at?->format('d M Y') ?? 'No expiry date',
        ];
    }

    public function png(array $details, ?int $voucherId = null, bool $forEmail = true): ?string
    {
        try {
            return $this->render($details, $forEmail);
        } catch (Throwable $e) {
            Log::warning('Gift voucher artwork could not be rendered.', [
                'voucher_id' => $voucherId,
                'exception' => $e::class,
                'reason' => $e->getMessage(),
            ]);

            return null;
        }
    }

    private function render(array $details, bool $forEmail): string
    {
        if (! function_exists('imagettfbbox')) {
            throw new RuntimeException('The gift voucher renderer requires PHP GD with FreeType.');
        }

        $artwork = $this->loadImage('voucher/artwork.png');
        if ($details['duration'] === '') {
            imagecopy($artwork, $this->loadImage('voucher/empty-duration.png'), 64, 360, 0, 0, 308, 80);
        }

        $regular = public_path('fonts/wheelmaster-voucher/Lato-Regular.ttf');
        $bold = public_path('fonts/wheelmaster-voucher/Lato-Bold.ttf');
        $messageLines = [];

        if ($details['message'] === '') {
            imagecopy($artwork, $this->loadImage('voucher/empty-message.png'), 0, 654, 0, 0, self::WIDTH, 162);
        } else {
            $message = $this->artworkText($details['message'], $forEmail
                ? 'See your personal message in the email.'
                : 'The personal message contains characters this image cannot display.');
            $messageLines = $this->wrap(mb_substr($message, 0, 2000), 801, $regular, 30, self::MESSAGE_MAX_LINES + 1);
            if (count($messageLines) > self::MESSAGE_MAX_LINES || mb_strlen($message) > 2000) {
                $messageLines = array_slice($messageLines, 0, self::MESSAGE_MAX_LINES - 1);
                $messageLines[] = $forEmail ? 'Read the full message in the email.' : 'Message shortened to fit the image.';
            }
        }

        $extra = max(0, count($messageLines) - 2) * self::MESSAGE_LINE_HEIGHT;
        $card = $extra ? $this->extendMessagePanel($artwork, $extra) : $artwork;
        $ink = imagecolorallocate($card, 8, 17, 62);
        $blue = imagecolorallocate($card, 3, 65, 221);
        $white = imagecolorallocate($card, 248, 251, 255);

        $logo = $this->loadImage('logo.png');
        imagecopyresampled($card, $logo, 107, 28, 0, 0, 505, 179, imagesx($logo), imagesy($logo));

        $this->fit($card, $this->artworkText($details['title'], 'Gift voucher'), 80, 267, 875, 99, 98, $bold, $ink);
        $this->fit($card, $details['duration'], 158, 373, 188, 52, 39, $bold, $blue);
        $this->fit($card, $this->artworkText($details['recipient'], $forEmail ? 'For the recipient named in the email' : 'For you'), 78, 437, 824, 129, 74, $bold, $ink, true);
        $this->fit($card, $this->artworkText($details['sender'], $forEmail ? 'See sender name in the email' : 'Gift giver'), 201, 608, 665, 56, 40, $bold, $ink);
        foreach ($messageLines as $line => $text) {
            $this->draw($card, $text, 258, 718 + $line * self::MESSAGE_LINE_HEIGHT, $regular, 30, $ink);
        }

        $this->fit($card, $details['code'], 238, 857 + $extra, 362, 58, 50, $bold, $white);
        $this->fit($card, $details['expiry'], 795, 857 + $extra, 322, 58, 46, $bold, $white);
        $booking = 'Book online at';
        $host = parse_url(self::BOOKING_URL, PHP_URL_HOST);
        $bookingWidth = $this->width($booking, $regular, 30) + 8;
        $hostWidth = $this->width($host, $bold, 30);
        $bookingLeft = intdiv(self::WIDTH - $bookingWidth - $hostWidth, 2);
        $this->draw($card, $booking, $bookingLeft, 949 + $extra, $regular, 30, $ink);
        $this->draw($card, $host, $bookingLeft + $bookingWidth, 949 + $extra, $bold, 30, $blue);
        imageline($card, $bookingLeft + $bookingWidth, 978 + $extra, $bookingLeft + $bookingWidth + $hostWidth, 978 + $extra, $blue);

        ob_start();
        try {
            if (! imagepng($card, null, 6)) {
                throw new RuntimeException('Unable to encode the gift voucher PNG.');
            }

            return ob_get_contents();
        } finally {
            ob_end_clean();
        }
    }

    private function loadImage(string $path): GdImage
    {
        $image = imagecreatefrompng(public_path('images/'.$path));
        if ($image === false) {
            throw new RuntimeException('Unable to load gift voucher artwork: '.$path);
        }

        return $image;
    }

    private function extendMessagePanel(GdImage $artwork, int $extra): GdImage
    {
        $card = imagecreatetruecolor(self::WIDTH, self::HEIGHT + $extra);
        imagecopy($card, $artwork, 0, 0, 0, 0, self::WIDTH, self::MESSAGE_FILL_Y);
        imagecopyresampled($card, $artwork, 0, self::MESSAGE_FILL_Y, 0, self::MESSAGE_FILL_Y, self::WIDTH, $extra, self::WIDTH, 1);
        imagecopy($card, $artwork, 0, self::MESSAGE_FILL_Y + $extra, 0, self::MESSAGE_FILL_Y, self::WIDTH, self::HEIGHT - self::MESSAGE_FILL_Y);

        return $card;
    }

    private function artworkText(string $text, string $fallback): string
    {
        // The artwork font covers these scripts. The HTML email carries the original for other scripts and emoji.
        return preg_match('/[^\p{Latin}\p{Greek}\p{Cyrillic}\p{Common}\p{Inherited}]|\p{Extended_Pictographic}/u', $text)
            ? $fallback
            : $text;
    }

    private function fit(GdImage $card, string $text, int $x, int $y, int $width, int $height, int $maxSize, string $font, int $color, bool $center = false): void
    {
        if ($text === '') {
            return;
        }

        for ($size = $maxSize; $size >= 10; $size--) {
            $lineHeight = (int) ceil($size * 1.05);
            $maxLines = intdiv($height, $lineHeight);
            if ($maxLines === 0) {
                continue;
            }
            $lines = $this->wrap($text, $width, $font, $size, $maxLines + 1);
            if (count($lines) <= $maxLines) {
                $top = $y + intdiv($height - count($lines) * $lineHeight, 2);
                foreach ($lines as $line => $value) {
                    $left = $center ? $x + intdiv($width - $this->width($value, $font, $size), 2) : $x;
                    $this->draw($card, $value, $left, $top + $line * $lineHeight + (int) round($size * .1), $font, $size, $color);
                }

                return;
            }
        }
    }

    private function wrap(string $text, int $width, string $font, int $size, int $limit): array
    {
        $lines = [];
        foreach (preg_split('/\R/u', $text) as $paragraph) {
            $line = '';
            foreach (preg_split('/\h+/u', $paragraph, -1, PREG_SPLIT_NO_EMPTY) as $word) {
                $candidate = $line === '' ? $word : $line.' '.$word;
                if ($this->width($candidate, $font, $size) <= $width) {
                    $line = $candidate;

                    continue;
                }
                if ($line !== '') {
                    $lines[] = $line;
                    $line = '';
                }
                if ($this->width($word, $font, $size) <= $width) {
                    $line = $word;
                } else {
                    preg_match_all('/\X/u', $word, $characters);
                    foreach ($characters[0] as $character) {
                        if ($line !== '' && $this->width($line.$character, $font, $size) > $width) {
                            $lines[] = $line;
                            $line = '';
                        }
                        $line .= $character;
                    }
                }
                if (count($lines) >= $limit) {
                    return array_slice($lines, 0, $limit);
                }
            }
            $lines[] = $line;
            if (count($lines) >= $limit) {
                break;
            }
        }

        return $lines;
    }

    private function width(string $text, string $font, int $size): int
    {
        $box = imagettfbbox($size * .75, 0, $font, $text);

        return max($box[0], $box[2], $box[4], $box[6]) - min($box[0], $box[2], $box[4], $box[6]);
    }

    private function draw(GdImage $card, string $text, int $x, int $y, string $font, int $size, int $color): void
    {
        if ($text === '') {
            return;
        }

        $points = $size * .75;
        $box = imagettfbbox($points, 0, $font, $text);
        imagettftext($card, $points, 0, $x - min($box[0], $box[2], $box[4], $box[6]), $y - min($box[1], $box[3], $box[5], $box[7]), $color, $font, $text);
    }
}
