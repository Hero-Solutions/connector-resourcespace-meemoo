<?php

declare(strict_types=1);

namespace App\Backfill;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** Only fixed diagnostic codes belong in the journal. API bodies and URLs may contain secrets. */
#[Exclude]
final class ArchiveFailure extends \RuntimeException {}
