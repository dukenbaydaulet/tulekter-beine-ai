<?php

namespace Tests\Feature;

use App\Services\PixverseApi;
use App\Services\StudioPhoto;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PixverseApiTest extends TestCase
{
    private function api(): PixverseApi
    {
        return new class('eyJlogin') extends PixverseApi
        {
            protected function pause(int $seconds): void {}
        };
    }

    public function test_an_image_is_uploaded_signed_generated_and_waited_for(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'pv').'.png';
        file_put_contents($file, 'png-bytes');
        Http::fake([
            'app-api.pixverse.ai/creative_platform/getUploadToken' => Http::response(['ErrCode' => 0, 'Resp' => ['Ak' => 'AK1', 'Sk' => 'SK1', 'Token' => 'STS1']]),
            'pixverse-fe-upload.s3.oss-accelerate.aliyuncs.com/*' => Http::response(''),
            'app-api.pixverse.ai/creative_platform/media/batch_upload_media' => Http::response(['ErrCode' => 0, 'Resp' => ['result' => [['path' => 'upload/x.png', 'url' => 'https://media.pixverse.ai/upload%2Fx.png', 'asset_id' => 5, 'err_msg' => '']]]]),
            'app-api.pixverse.ai/creative_platform/image/i2i' => Http::response(['ErrCode' => 0, 'Resp' => ['image_id' => 77, 'cost_credits' => 0]]),
            'app-api.pixverse.ai/creative_platform/image/detail' => Http::sequence()
                ->push(['ErrCode' => 0, 'Resp' => ['image_status' => 10]])
                ->push(['ErrCode' => 0, 'Resp' => ['image_status' => 1, 'image_url' => 'https://media.pixverse.ai/done.png', 'model' => 'gpt-image-2.5-sunburst']]),
        ]);

        $receipt = $this->api()->createImage([$file], 'restore', 'gpt-image-2.5-sunburst', '3:4', '1080p', true);

        $this->assertSame(['image_id' => 77, 'status' => 'completed', 'image_url' => 'https://media.pixverse.ai/done.png'], array_intersect_key($receipt, array_flip(['image_id', 'status', 'image_url'])));
        Http::assertSent(function (Request $request) {
            return $request->method() === 'PUT'
                && str_starts_with($request->url(), 'https://pixverse-fe-upload.s3.oss-accelerate.aliyuncs.com/upload/')
                && str_contains($request->header('authorization')[0], 'Credential=AK1/'.gmdate('Ymd').'/us-west-1/s3/aws4_request')
                && $request->header('x-amz-security-token')[0] === 'STS1'
                && $request->body() === 'png-bytes';
        });
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), 'image/i2i')
            && $request['relax_mode'] === true && $request['customer_img_paths'] === ['upload/x.png']
            && $request['model_name_default'] === 'GPT Image 2.5 Sunburst' && $request->header('token')[0] === 'eyJlogin');
        unlink($file);
    }

    public function test_pixverse_errors_become_cli_exit_codes(): void
    {
        Http::fake(['app-api.pixverse.ai/*' => Http::sequence()
            ->push(['ErrCode' => 500063, 'ErrMsg' => 'Concurrent generation limit reached'])
            ->push(['ErrCode' => 500043, 'ErrMsg' => 'Insufficient credits'])
            ->push('', 401)]);

        $busy = StudioPhoto::pixverse(['account', 'slots', '--json'], 'eyJa');
        $this->assertSame(StudioPhoto::CONCURRENCY_LIMIT, $busy->run());
        $this->assertSame(4, StudioPhoto::pixverse(['account', 'slots', '--json'], 'eyJa')->run());
        $rejected = StudioPhoto::pixverse(['account', 'slots', '--json'], 'eyJa');
        $this->assertSame(3, $rejected->run());
        $this->assertStringContainsString('токенді қабылдамады', $rejected->message());
    }

    public function test_the_grow_up_template_sends_the_template_fields_and_both_photos(): void
    {
        Http::fake([
            'app-api.pixverse.ai/creative_platform/template/detail' => Http::response(['ErrCode' => 0, 'Resp' => ['template_type' => 1, 'effect_type' => '2', 'supported_features' => [1000], 'video_base_cost' => 20, 'fixed_cost' => 0, 'template_model' => 'v6', 'duration' => 5, 'display_prompt' => 'Start time travel with one click']]),
            'app-api.pixverse.ai/creative_platform/getUploadToken' => Http::response(['ErrCode' => 0, 'Resp' => ['Ak' => 'a', 'Sk' => 's', 'Token' => 't']]),
            'pixverse-fe-upload.s3.oss-accelerate.aliyuncs.com/*' => Http::response(''),
            'media.pixverse.ai/*' => Http::response('jpg-bytes'),
            'app-api.pixverse.ai/creative_platform/media/batch_upload_media' => Http::sequence()
                ->push(['ErrCode' => 0, 'Resp' => ['result' => [['path' => 'upload/past.jpg']]]])
                ->push(['ErrCode' => 0, 'Resp' => ['result' => [['path' => 'upload/now.jpg']]]]),
            'app-api.pixverse.ai/creative_platform/video/i2v' => Http::response(['ErrCode' => 0, 'Resp' => ['video_id' => 9, 'cost_credits' => 30]]),
            'app-api.pixverse.ai/creative_platform/video/list/detail' => Http::response(['ErrCode' => 0, 'Resp' => ['video_status' => 1, 'url' => 'https://media.pixverse.ai/grow.mp4']]),
        ]);

        $receipt = $this->api()->createTemplate('335104003407232', ['https://media.pixverse.ai/past.jpg', 'https://media.pixverse.ai/now.jpg'], '540p');

        $this->assertSame('https://media.pixverse.ai/grow.mp4', $receipt['video_url']);
        $this->assertSame(30, $receipt['cost_credits']);
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), 'video/i2v')
            && $request['template_id'] === 335104003407232 && $request['customer_img_paths'] === ['upload/past.jpg', 'upload/now.jpg']
            && $request['customer_img_count'] === 2 && $request['quality'] === '540p' && $request['effect_type'] === '2');
    }
}
