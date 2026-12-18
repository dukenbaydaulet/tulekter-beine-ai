<?php

namespace App\Services;

use App\Exceptions\PixverseException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * PixVerse's web API, called straight from PHP with an account's login token: the same requests the PixVerse CLI
 * (MIT licence, see resources/pixverse/LICENSE) makes, so the site runs on hosts that cannot start other programs.
 */
class PixverseApi
{
    public const BASE = 'https://app-api.pixverse.ai/creative_platform/';

    private const UPLOAD_HOST = 'pixverse-fe-upload.s3.oss-accelerate.aliyuncs.com';

    private const UPLOAD_REGION = 'us-west-1';

    /** Generation states: done, still running, failed. */
    private const DONE = [1];

    private const RUNNING = [5, 9, 10];

    private const FAILED = [7, 8, 17];

    private const MEMBERSHIPS = [0 => 'Free', 1 => 'Standard', 2 => 'Pro', 3 => 'Premium', 4 => 'Standard', 5 => 'Pro', 6 => 'Premium', 7 => 'Pro', 8 => 'Ultra'];

    public function __construct(private string $token) {}

    /**
     * @return array<string, mixed>
     */
    public function accountInfo(): array
    {
        $user = $this->call('GET', 'getUserInfo');
        $credits = $this->call('GET', 'user/credits');
        $daily = (int) ($credits['credit_daily'] ?? 0);
        $monthly = (int) ($credits['credit_monthly'] ?? 0);
        $package = (int) ($credits['credit_package'] ?? 0);

        return [
            'accountId' => $user['AccountId'] ?? $user['AccId'] ?? null,
            'nickname' => $user['Nickname'] ?? null,
            'username' => $user['Username'] ?? null,
            'memberType' => (int) ($user['MemberType'] ?? 0),
            'memberLabel' => self::MEMBERSHIPS[(int) ($user['MemberType'] ?? 0)] ?? 'Member',
            'credits' => ['daily' => $daily, 'membership' => $monthly, 'bonus' => $package, 'total' => $daily + $monthly + $package],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function slots(): array
    {
        return $this->call('GET', 'user/credits/concurrency');
    }

    /**
     * Spent-credit records, newest first.
     *
     * @return array{total: int, page: int, limit: int, items: list<array<string, mixed>>}
     */
    public function usage(int $page, int $limit): array
    {
        $response = $this->call('POST', 'user/credits/records/v2', ['Offset' => ($page - 1) * $limit, 'Limit' => $limit, 'type' => 2]);

        return ['total' => (int) ($response['total'] ?? 0), 'page' => $page, 'limit' => $limit, 'items' => $response['items'] ?? []];
    }

    /**
     * @return array<string, mixed>
     */
    public function template(string $id): array
    {
        return $this->call('POST', 'template/detail', ['template_id' => (int) $id]);
    }

    /**
     * Put a file into the account's PixVerse library and return its public address.
     *
     * @return array{path: string, url: string, asset_id: ?string}
     */
    public function upload(string $file, ?string $originalName = null): array
    {
        $extension = strtolower(pathinfo($originalName ?? $file, PATHINFO_EXTENSION)) ?: 'bin';
        $name = Str::uuid()->toString().'.'.$extension;
        $path = 'upload/'.$name;
        $keys = $this->call('POST', 'getUploadToken');
        $this->putObject($path, File::get($file), self::mime($extension), $keys);
        $label = basename($originalName ?? $file);
        if (in_array($extension, ['jpg', 'jpeg', 'png', 'webp'], true)) {
            $result = $this->call('POST', 'media/batch_upload_media', ['images' => [['name' => $name, 'size' => filesize($file), 'path' => $path, 'fileName' => $label]]])['result'][0] ?? [];
            if (($result['err_msg'] ?? '') !== '') {
                throw new PixverseException('PixVerse суретті қабылдамады: '.$result['err_msg'], 1);
            }
        } elseif (in_array($extension, ['mp4', 'mov', 'mp3', 'm4a', 'wav'], true)) {
            $type = in_array($extension, ['mp4', 'mov'], true) ? 1 : 2;
            $result = $this->call('POST', 'media/upload', ['name' => $name, 'path' => $path, 'type' => $type, 'file_name' => $label]);
        } else {
            $result = [];
        }

        return [
            'path' => $result['path'] ?? $path,
            'url' => $result['url'] ?? 'https://media.pixverse.ai/'.rawurlencode($path),
            'asset_id' => isset($result['asset_id']) ? (string) $result['asset_id'] : null,
        ];
    }

    /**
     * Images given to a generation are uploaded first, as the CLI does: a local file directly, a link after downloading it.
     */
    public function imagePath(string $source): string
    {
        if (! StudioMedia::isRemote($source)) {
            return $this->upload($source)['path'];
        }
        $extension = strtolower(pathinfo(parse_url($source, PHP_URL_PATH) ?: '', PATHINFO_EXTENSION)) ?: 'png';
        $temporary = tempnam(sys_get_temp_dir(), 'pixverse-').'.'.$extension;
        try {
            $response = Http::timeout(300)->sink($temporary)->get($source);
            if (! $response->successful()) {
                throw new PixverseException('Суретті жүктеп алу мүмкін болмады: HTTP '.$response->status(), 1);
            }

            return $this->upload($temporary, basename(rawurldecode(parse_url($source, PHP_URL_PATH) ?: 'image.'.$extension)))['path'];
        } finally {
            File::delete($temporary);
        }
    }

    /**
     * @param  list<string>  $images
     * @return array<string, mixed>
     */
    public function createImage(array $images, string $prompt, string $model, ?string $ratio, ?string $quality, bool $relax): array
    {
        $body = array_filter([
            'relax_mode' => $relax ?: null,
            'background' => 'auto',
            'prompt' => $prompt,
            'model' => $model,
            'quality' => $quality,
            'create_count' => 1,
            'aspect_ratio' => $ratio,
            'detail_level' => 'low',
            'customer_img_paths' => array_map(fn ($image) => $this->imagePath($image), $images),
            'seed' => 0,
            'model_name_default' => PixverseCatalog::displayName('image', $model),
        ], fn ($value) => $value !== null);
        $created = $this->call('POST', 'image/i2i', $body);
        $id = $created['image_id'] ?? $created['success_ids'][0] ?? throw new PixverseException('PixVerse суретті бастамады: '.json_encode($created), 5);

        return $this->finish('image', (string) $id, (int) ($created['cost_credits'] ?? 0));
    }

    /**
     * @param  list<string>  $images
     * @return array<string, mixed>
     */
    public function createTemplate(string $templateId, array $images, ?string $quality): array
    {
        $template = $this->template($templateId);
        $model = (string) ($template['template_model'] ?? 'v6');
        $body = [
            'template_id' => (int) $templateId,
            'template_type' => $template['template_type'] ?? 1,
            'effect_type' => $template['effect_type'] ?? '1',
            'supported_features' => $template['supported_features'] ?? [],
            'video_base_cost' => $template['video_base_cost'] ?? 0,
            'fixed_cost' => $template['fixed_cost'] ?? 0,
            'model' => $model,
            'quality' => $quality ?: ($template['qualities'][0] ?? '540p'),
            'duration' => (int) ($template['duration'] ?? 5),
            'create_count' => 1,
            'customer_img_count' => count($images),
            'prompt' => (string) ($template['display_prompt'] ?? ''),
            'customer_img_paths' => array_map(fn ($image) => $this->imagePath($image), $images),
            'model_name_default' => PixverseCatalog::displayName('video', $model),
        ];
        $created = $this->call('POST', 'video/i2v', $body);
        $id = $created['video_id'] ?? $created['success_ids'][0] ?? throw new PixverseException('PixVerse видеоны бастамады: '.json_encode($created), 5);

        return $this->finish('video', (string) $id, (int) ($created['cost_credits'] ?? 0));
    }

    /**
     * @return array<string, mixed>
     */
    public function createVideo(string $image, string $prompt, string $model, ?string $quality, int $duration, bool $relax): array
    {
        $body = array_filter([
            'relax_mode' => $relax ?: null,
            'prompt' => $prompt,
            'model' => $model,
            'duration' => $duration,
            'quality' => $quality,
            'create_count' => 1,
            'customer_img_path' => $this->imagePath($image),
            'audio' => 1,
            'multi_shot' => 1,
            'model_name_default' => PixverseCatalog::displayName('video', $model),
        ], fn ($value) => $value !== null);
        $created = $this->call('POST', 'video/i2v', $body);
        $id = $created['video_id'] ?? $created['success_ids'][0] ?? throw new PixverseException('PixVerse видеоны бастамады: '.json_encode($created), 5);

        return $this->finish('video', (string) $id, (int) ($created['cost_credits'] ?? 0));
    }

    /**
     * @return array<string, mixed>
     */
    public function detail(string $type, string $id): array
    {
        return $type === 'video'
            ? $this->call('POST', 'video/list/detail', ['video_id' => (int) $id])
            : $this->call('POST', 'image/detail', ['image_id' => (int) $id]);
    }

    /**
     * Wait for a generation to finish and describe it the way the CLI's receipt does.
     *
     * @return array<string, mixed>
     */
    public function finish(string $type, string $id, int $cost = 0, int $timeout = 1800): array
    {
        $deadline = time() + $timeout;
        $intervals = [2, 5, 10];
        for ($attempt = 0; ; $attempt++) {
            $detail = $this->detail($type, $id);
            $status = (int) ($detail[$type.'_status'] ?? 0);
            if (in_array($status, self::DONE, true)) {
                break;
            }
            if (in_array($status, self::FAILED, true)) {
                throw new PixverseException('PixVerse генерациясы сәтсіз аяқталды'.($status === 7 ? ' (модерациядан өтпеді)' : '').' — status '.$status, 5);
            }
            if (time() >= $deadline) {
                throw new PixverseException('PixVerse генерациясы уақытында бітпеді.', 2);
            }
            $this->pause($intervals[min($attempt, 2)]);
        }
        $url = $type === 'video' ? ($detail['url'] ?? null) : ($detail['image_url'] ?? null);

        return array_filter([
            $type.'_id' => (int) $id,
            'status' => 'completed',
            $type.'_url' => $url,
            'cover_url' => $detail['first_frame'] ?? null,
            'prompt' => $detail['prompt'] ?? null,
            'model' => $detail['model'] ?? null,
            'duration' => $detail['duration'] ?? null,
            'width' => $detail['output_width'] ?? $detail['width'] ?? null,
            'height' => $detail['output_height'] ?? $detail['height'] ?? null,
            'created_at' => $detail['created_at'] ?? null,
            'cost_credits' => $cost,
        ], fn ($value) => $value !== null);
    }

    protected function pause(int $seconds): void
    {
        sleep($seconds);
    }

    /**
     * One API call; PixVerse answers HTTP 200 with its own error code in ErrCode.
     *
     * @param  array<string, mixed>|null  $body
     * @return array<string, mixed>
     */
    public function call(string $method, string $path, ?array $body = null): array
    {
        try {
            $request = $this->client();
            $response = $method === 'GET' ? $request->get(self::BASE.$path) : ($body === null ? $request->post(self::BASE.$path) : $request->asJson()->post(self::BASE.$path, $body));
        } catch (ConnectionException $error) {
            throw new PixverseException('PixVerse-ке қосылу мүмкін болмады (желі қатесі): '.$error->getMessage(), 1);
        }
        if ($response->status() === 401 || $response->status() === 403) {
            throw new PixverseException('PixVerse бұл токенді қабылдамады: токен жарамсыз немесе мерзімі өткен.', 3);
        }
        $data = $response->json();
        if (! is_array($data)) {
            throw new PixverseException('PixVerse жауабы түсініксіз: HTTP '.$response->status(), 1);
        }
        $code = (int) ($data['ErrCode'] ?? 0);
        if ($code !== 0) {
            throw new PixverseException('PixVerse қатесі: '.($data['ErrMsg'] ?? 'код '.$code), self::exitCode($code, (string) ($data['ErrMsg'] ?? '')), $code);
        }

        return is_array($data['Resp'] ?? null) ? $data['Resp'] : [];
    }

    /**
     * Map PixVerse's error to the CLI's exit codes, which the rest of the site already understands.
     */
    public static function exitCode(int $code, string $message): int
    {
        $text = strtolower($message);

        return match (true) {
            str_contains($text, 'concurren') || str_contains($text, 'too many') || str_contains($text, 'in progress') => 7,
            str_contains($text, 'credit') || str_contains($text, 'insufficient') || str_contains($text, 'subscri') => 4,
            str_contains($text, 'token') || str_contains($text, 'login') || str_contains($text, 'unauthor') => 3,
            str_contains($text, 'moderat') || str_contains($text, 'sensitive') || str_contains($text, 'violat') => 5,
            str_contains($text, 'param') || str_contains($text, 'invalid') || str_contains($text, 'support') => 6,
            default => 1,
        };
    }

    private function client(): PendingRequest
    {
        return Http::timeout(120)->connectTimeout(20)->withHeaders([
            'token' => $this->token,
            'accept-language' => 'en-US',
            'ai-trace-id' => Str::uuid()->toString(),
            'x-platform' => 'CLI',
            'x-cli-source' => 'cli',
        ]);
    }

    /**
     * PUT the file into PixVerse's upload bucket (Alibaba OSS, S3 API) with the short-lived keys getUploadToken gave.
     *
     * @param  array<string, mixed>  $keys
     */
    private function putObject(string $path, string $contents, string $type, array $keys): void
    {
        $now = gmdate('Ymd\THis\Z');
        $date = substr($now, 0, 8);
        $headers = [
            'content-type' => $type,
            'host' => self::UPLOAD_HOST,
            'x-amz-content-sha256' => 'UNSIGNED-PAYLOAD',
            'x-amz-date' => $now,
            'x-amz-security-token' => (string) ($keys['Token'] ?? ''),
            'x-oss-forbid-overwrite' => 'true',
        ];
        ksort($headers);
        $canonicalHeaders = implode('', array_map(fn ($name, $value) => $name.':'.trim($value)."\n", array_keys($headers), $headers));
        $signed = implode(';', array_keys($headers));
        $uri = '/'.implode('/', array_map('rawurlencode', explode('/', $path)));
        $canonical = "PUT\n$uri\n\n$canonicalHeaders\n$signed\nUNSIGNED-PAYLOAD";
        $scope = $date.'/'.self::UPLOAD_REGION.'/s3/aws4_request';
        $toSign = "AWS4-HMAC-SHA256\n$now\n$scope\n".hash('sha256', $canonical);
        $key = hash_hmac('sha256', 'aws4_request', hash_hmac('sha256', 's3', hash_hmac('sha256', self::UPLOAD_REGION, hash_hmac('sha256', $date, 'AWS4'.($keys['Sk'] ?? ''), true), true), true), true);
        $signature = hash_hmac('sha256', $toSign, $key);
        $response = Http::timeout(600)->withHeaders([
            ...$headers,
            'authorization' => 'AWS4-HMAC-SHA256 Credential='.($keys['Ak'] ?? '').'/'.$scope.', SignedHeaders='.$signed.', Signature='.$signature,
        ])->withBody($contents, $type)->put('https://'.self::UPLOAD_HOST.$uri);
        if (! $response->successful()) {
            throw new PixverseException('PixVerse-ке файл жүктелмеді: HTTP '.$response->status(), 1);
        }
    }

    private static function mime(string $extension): string
    {
        return [
            'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp',
            'mp4' => 'video/mp4', 'mov' => 'video/quicktime', 'mp3' => 'audio/mpeg', 'm4a' => 'audio/mp4', 'wav' => 'audio/wav',
        ][$extension] ?? 'application/octet-stream';
    }
}
