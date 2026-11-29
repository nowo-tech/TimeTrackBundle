<?php

declare(strict_types=1);

namespace Nowo\TimeTrackBundle\Enum;

/**
 * Since 2.5.0: where a change of an entry came from (`time_track_entry_revisions.channel`): the web UI, a client of the
 * client API (by token client type: `desktop`, `extension`, or `api` for any other client), an MCP tool, a console
 * command, or the bundle itself (`system`).
 */
enum EntryChangeChannel: string
{
    case Web       = 'web';
    case Desktop   = 'desktop';
    case Extension = 'extension';
    case Api       = 'api';
    case Mcp       = 'mcp';
    case Cli       = 'cli';
    case System    = 'system';

    /**
     * The channel of a client API token type.
     */
    public static function fromClientType(ClientType $type): self
    {
        return match ($type) {
            ClientType::Desktop   => self::Desktop,
            ClientType::Extension => self::Extension,
            ClientType::Web       => self::Api,
        };
    }
}
