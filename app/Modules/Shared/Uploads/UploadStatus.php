<?php

namespace App\Modules\Shared\Uploads;

use App\Modules\Shared\StatusTables\StatusTable;

/**
 * An upload's states and the moves between them (AD-4): uploading, then
 * checking once every part has arrived, then ready or refused, which are the
 * checks' verdicts, or unchecked when they could not be made. Only a ready
 * upload is ever served.
 */
enum UploadStatus: string implements StatusTable
{
    case Uploading = 'uploading';
    case Checking = 'checking';
    case Ready = 'ready';
    case Refused = 'refused';
    case Unchecked = 'unchecked';

    public const CHECK = 'check';

    public const PROMOTE = 'promote';

    public const REFUSE = 'refuse';

    public const GIVE_UP = 'give_up';

    public static function moves(): array
    {
        return [
            self::CHECK => ['from' => [self::Uploading], 'to' => self::Checking],
            self::PROMOTE => ['from' => [self::Checking], 'to' => self::Ready],
            self::REFUSE => ['from' => [self::Checking], 'to' => self::Refused],
            self::GIVE_UP => ['from' => [self::Checking], 'to' => self::Unchecked],
        ];
    }

    public function label(): string
    {
        return match ($this) {
            self::Uploading => 'Sending',
            self::Checking => 'Checking',
            self::Ready => 'Ready',
            self::Refused => 'Refused',
            self::Unchecked => 'Not checked',
        };
    }
}
