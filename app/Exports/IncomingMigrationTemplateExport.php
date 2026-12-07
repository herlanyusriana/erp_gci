<?php

namespace App\Exports;

use App\Exports\IncomingMigration\ArrivalTemplateSheet;
use App\Exports\IncomingMigration\MasterReferenceSheet;
use App\Exports\IncomingMigration\PoTemplateSheet;
use App\Exports\IncomingMigration\ReceiveTemplateSheet;
use Maatwebsite\Excel\Concerns\Export;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;

class IncomingMigrationTemplateExport implements Export, WithMultipleSheets
{
    /** @return list<Export> */
    public function sheets(): array
    {
        return [
            new PoTemplateSheet,
            new ArrivalTemplateSheet,
            new ReceiveTemplateSheet,
            new MasterReferenceSheet,
        ];
    }
}
