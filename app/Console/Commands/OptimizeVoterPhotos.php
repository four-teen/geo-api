<?php

namespace App\Console\Commands;

use App\Support\RecipientPhotos;
use FilesystemIterator;
use Illuminate\Console\Command;

class OptimizeVoterPhotos extends Command
{
    protected $signature = 'bow:voters:optimize-photos';
    protected $description = 'Create smaller copies of existing voter and house photos for the voter registry';

    public function handle(): int
    {
        if (!extension_loaded('gd') || empty(gd_info()['JPEG Support'])) {
            $this->error('Enable PHP GD with JPEG support before optimizing voter photos.');
            return self::FAILURE;
        }

        $totals = ['created' => 0, 'existing' => 0, 'small' => 0, 'skipped' => 0];
        foreach (array_keys(RecipientPhotos::UPLOAD_LIMITS) as $directory) {
            $path = public_path($directory);
            if (!is_dir($path)) {
                continue;
            }
            foreach (new FilesystemIterator($path, FilesystemIterator::SKIP_DOTS) as $file) {
                if ($file->isFile() && !$file->isLink()) {
                    $status = RecipientPhotos::createPreview($directory . '/' . $file->getFilename());
                    $totals[$status]++;
                }
            }
        }

        $this->table(['Copies created', 'Existing copies', 'Original already small or smaller', 'Skipped'], [$totals]);

        return self::SUCCESS;
    }
}
