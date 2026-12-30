<?php

declare(strict_types=1);

namespace GetPayin\Paylink\Core;

/**
 * What a version 2 signature was made for. The context is the first line of the
 * signed text, so a signature made for one purpose never verifies as another:
 * `Webhook` for webhook deliveries, `Redirect` for the browser return link,
 * `AppReturn` for a mobile app's return link, and `Request` for calls you make.
 */
enum SignatureContext: string
{
    case Webhook = 'webhook';
    case Redirect = 'redirect';
    case AppReturn = 'app_return';
    case Request = 'request';
}
