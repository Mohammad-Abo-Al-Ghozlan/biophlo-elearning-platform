<?php

namespace Tests\Unit;

use App\Services\Runtime\ScormArchive;
use App\Services\Runtime\ScormCloud;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;
use ZipArchive;

final class ScormPackageTest extends TestCase
{
    public function test_reads_a_local_manifest_without_extracting_files(): void
    {
        $manifest = <<<'XML'
            <manifest xmlns="http://www.imsglobal.org/xsd/imscp_v1p1" xmlns:adlcp="http://www.adlnet.org/xsd/adlcp_v1p3">
              <metadata><schema>ADL SCORM</schema><schemaversion>2004 4th Edition</schemaversion></metadata>
              <organizations><organization identifier="main"><item identifier="unit" identifierref="lesson"/></organization></organizations>
              <resources><resource identifier="lesson" adlcp:scormType="sco" href="player.html"/></resources>
            </manifest>
            XML;
        $this->withArchive(['imsmanifest.xml' => $manifest, 'player.html' => '<p>Synthetic player</p>'], function (string $path): void {
            $this->assertSame('scorm_2004', (new ScormArchive)->standard($path));
        });
        $this->withArchive(['imsmanifest.xml' => $manifest, 'absent.html' => 'No launch page'], function (string $path): void {
            $this->expectException(ValidationException::class);
            (new ScormArchive)->standard($path);
        });
    }

    public function test_provider_launch_uses_a_short_lived_link_on_the_exact_player_origin(): void
    {
        Config::set([
            'learning.runtime.enabled' => true, 'learning.runtime.app_id' => 'fixture',
            'learning.runtime.app_secret' => 'test-client', 'learning.runtime.postback_user' => 'fixture',
            'learning.runtime.postback_secret' => str_repeat('x', 32),
        ]);
        $url = 'https://cloud.scorm.com/api/cloud/registration/launch/example';
        Http::preventStrayRequests();
        Http::fake(['https://cloud.scorm.com/api/v2/registrations/example/launchLink' => Http::response(['launchLink' => $url])]);
        $this->assertSame($url, (new ScormCloud)->launch('example'));
        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST' && $request['expiry'] === 120 && $request['redirectOnExitUrl'] === 'blank');
        $this->assertFalse(ScormCloud::safeLaunch('https://example.test/api/cloud/registration/launch/example'));
        $this->assertFalse(ScormCloud::safeLaunch('http://cloud.scorm.com/api/cloud/registration/launch/example'));
    }

    /** @param array<string, string> $entries */
    private function withArchive(array $entries, callable $inspect): void
    {
        $file = tmpfile();
        $this->assertIsResource($file);
        $path = stream_get_meta_data($file)['uri'];
        try {
            $zip = new ZipArchive;
            $this->assertTrue($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE));
            foreach ($entries as $name => $contents) {
                $zip->addFromString($name, $contents);
            }
            $zip->close();
            $inspect($path);
        } finally {
            fclose($file);
        }
    }
}
