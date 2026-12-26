<?php

namespace App\Enums;

/**
 * How the Claude connector treats one admin-panel route. Each kind is run by
 * its own MCP tool, so a person can allow reads freely and still be asked
 * before anything sensitive.
 */
enum AdminActionKind: string
{
    case Read = 'read';
    case Change = 'change';
    case Sensitive = 'sensitive';
    case Upload = 'upload';
}
