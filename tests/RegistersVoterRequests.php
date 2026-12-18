<?php

namespace Tests;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

trait RegistersVoterRequests
{
    private ?string $registrationPublicPath = null;

    protected function tearDown(): void
    {
        try {
            if ($this->registrationPublicPath !== null) {
                File::deleteDirectory($this->registrationPublicPath);
            }
        } finally {
            parent::tearDown();
        }
    }

    private function registerVoter(string $route, array $fields): TestResponse
    {
        $this->registrationPublicPath ??= sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'geo-voter-' . Str::uuid();
        $this->app->instance('path.public', $this->registrationPublicPath);
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jP9sAAAAASUVORK5CYII=');

        return $this->post($route, $fields + [
            'precinct_no' => '0110A',
            'voters_id_number' => 'TEST-REGISTRATION-123',
            'middle_name' => '__NONE__',
            'extension' => '__NONE__',
            'birthdate' => '1987-04-23',
            'occupation' => 'Teacher',
            'purok_id' => '0',
            'marital_status' => 'SINGLE',
            'phone_number' => '__NONE__',
            'religion' => '__NONE__',
            'tribe_id' => '0',
            'sex' => 'FEMALE',
            'status' => 'ACTIVE',
            'household_action' => 'create',
            'profile_picture' => UploadedFile::fake()->createWithContent('voter.png', $png),
            'house_picture' => UploadedFile::fake()->createWithContent('house.png', $png),
        ], ['Accept' => 'application/json']);
    }
}
