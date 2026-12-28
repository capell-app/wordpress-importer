<?php

declare(strict_types=1);

namespace Capell\WordPressImporter\Models;

use Capell\Core\Support\TableName;
use Illuminate\Database\Eloquent\Model;
use Override;

/**
 * A taxonomy a WordPress import created, viewed as a rollback target.
 *
 * @property int $id
 * @property int $site_id
 */
final class WordPressImportedTaxonomy extends Model
{
    /** @var list<string> */
    protected $guarded = ['*'];

    #[Override]
    public function getTable(): string
    {
        return TableName::resolve('taxonomies');
    }
}
