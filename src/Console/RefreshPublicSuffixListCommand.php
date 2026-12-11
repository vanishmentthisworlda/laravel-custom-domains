<?php

namespace Vanishment\CustomDomains\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Throwable;
use Vanishment\CustomDomains\Support\Hostname;

class RefreshPublicSuffixListCommand extends Command
{
    protected $signature = 'custom-domains:refresh-psl';

    protected $description = 'Download the latest Public Suffix List used to detect apex domains.';

    public function handle(): int
    {
        try {
            $body = Http::timeout(30)->get('https://publicsuffix.org/list/public_suffix_list.dat')->throw()->body();
        } catch (Throwable $e) {
            $this->error('Download failed, keeping the current list: '.$e->getMessage());

            return self::FAILURE;
        }

        if (! str_contains($body, '===BEGIN ICANN DOMAINS===') || strlen($body) < 100_000) {
            $this->error('Downloaded list looks invalid, keeping the current list.');

            return self::FAILURE;
        }

        File::ensureDirectoryExists(dirname(Hostname::refreshedListPath()));
        File::put(Hostname::refreshedListPath(), $body);
        Hostname::flushRules();

        $this->info('Public Suffix List updated.');

        return self::SUCCESS;
    }
}
