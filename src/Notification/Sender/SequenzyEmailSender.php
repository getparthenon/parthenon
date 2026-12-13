<?php

declare(strict_types=1);

/*
 * Copyright (C) 2020-2025 Iain Cambridge
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU LESSER GENERAL PUBLIC LICENSE as published by
 * the Free Software Foundation, either version 2.1 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU Lesser General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */

namespace Parthenon\Notification\Sender;

use Nyholm\Psr7\Request;
use Parthenon\Common\Http\ClientInterface;
use Parthenon\Common\LoggerAwareTrait;
use Parthenon\Notification\Configuration;
use Parthenon\Notification\EmailInterface;
use Parthenon\Notification\EmailSenderInterface;
use Parthenon\Notification\Exception\UnableToSendMessageException;

final class SequenzyEmailSender implements EmailSenderInterface
{
    use LoggerAwareTrait;

    public const DEFAULT_ENDPOINT = 'https://api.sequenzy.com/api/v1/transactional/send';

    public function __construct(
        private ClientInterface $httpClient,
        private Configuration $configuration,
        private string $apiKey,
        private string $endpoint = self::DEFAULT_ENDPOINT,
    ) {
    }

    public function send(EmailInterface $message)
    {
        if ('' === trim($this->apiKey) || 'please-set-api-key' === $this->apiKey) {
            throw new UnableToSendMessageException('Sequenzy API key is not configured');
        }

        $fromAddress = $message->getFromAddress() ?? $this->configuration->getFromAddress();
        $fromName = $message->getFromName() ?? $this->configuration->getFromName();
        $from = '' !== trim((string) $fromName)
            ? sprintf('%s <%s>', $fromName, $fromAddress)
            : (string) $fromAddress;

        $payload = [
            'to' => $message->getToAddress(),
        ];

        if ('' !== trim($from)) {
            $payload['from'] = $from;
        }

        if ($message->isTemplate()) {
            $payload['slug'] = $message->getTemplateName();
            $variables = $message->getTemplateVariables();
            if (!empty($variables)) {
                $payload['variables'] = $variables;
            }
        } else {
            $payload['subject'] = (string) $message->getSubject();
            $payload['body'] = (string) $message->getContent();
        }

        $attachments = [];
        foreach ($message->getAttachments() as $attachment) {
            $attachments[] = [
                'filename' => $attachment->getName(),
                'content' => base64_encode((string) $attachment->getContent()),
            ];
        }
        if (!empty($attachments)) {
            $payload['attachments'] = $attachments;
        }

        try {
            $body = json_encode($payload, \JSON_THROW_ON_ERROR);
            $request = new Request(
                'POST',
                $this->endpoint,
                [
                    'Authorization' => 'Bearer '.$this->apiKey,
                    'Content-Type' => 'application/json',
                ],
                $body
            );

            $response = $this->httpClient->sendRequest($request);
            $statusCode = $response->getStatusCode();
            $rawResponse = (string) $response->getBody();
            $decoded = json_decode($rawResponse, true);
            $apiFailed = is_array($decoded) && isset($decoded['success']) && false === $decoded['success'];

            if ($statusCode >= 400 || $apiFailed) {
                $errorDetail = is_array($decoded) && isset($decoded['error']) && is_string($decoded['error'])
                    ? $decoded['error']
                    : ('' !== $rawResponse ? $rawResponse : 'HTTP '.$statusCode);
                throw new \RuntimeException(sprintf('Sequenzy API error (%d): %s', $statusCode, $errorDetail));
            }

            $this->getLogger()->info('Sent email using Sequenzy');
        } catch (\Throwable $e) {
            $this->getLogger()->warning('Unable to send email using Sequenzy', ['exception_message' => $e->getMessage()]);
            throw new UnableToSendMessageException($e->getMessage(), (int) $e->getCode(), $e);
        }
    }
}
