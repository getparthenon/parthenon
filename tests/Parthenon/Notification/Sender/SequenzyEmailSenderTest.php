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

use Nyholm\Psr7\Response;
use Parthenon\Common\Http\ClientInterface;
use Parthenon\Notification\Attachment;
use Parthenon\Notification\Configuration;
use Parthenon\Notification\EmailInterface;
use Parthenon\Notification\Exception\UnableToSendMessageException;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;

class SequenzyEmailSenderTest extends TestCase
{
    public const TO_EMAIL = 'to@example.org';
    public const FROM_EMAIL = 'from@example.org';
    public const SUBJECT = 'Subject';
    public const CONTENT = '<p>An email from a test</p>';
    public const TEMPLATE_NAME = 'welcome-email';
    public const TEMPLATE_ARRAY = ['firstName' => 'Jane'];

    public function testSendsNonTemplate(): void
    {
        $httpClient = $this->createMock(ClientInterface::class);
        $message = $this->createMock(EmailInterface::class);

        $message->method('isTemplate')->willReturn(false);
        $message->method('getFromAddress')->willReturn(self::FROM_EMAIL);
        $message->method('getFromName')->willReturn('Acme');
        $message->method('getToAddress')->willReturn(self::TO_EMAIL);
        $message->method('getSubject')->willReturn(self::SUBJECT);
        $message->method('getContent')->willReturn(self::CONTENT);
        $message->method('getAttachments')->willReturn([]);

        $httpClient->expects($this->once())
            ->method('sendRequest')
            ->with($this->callback(function (RequestInterface $request): bool {
                $this->assertSame('POST', $request->getMethod());
                $this->assertSame(SequenzyEmailSender::DEFAULT_ENDPOINT, (string) $request->getUri());
                $this->assertSame('Bearer seq_live_test_key', $request->getHeaderLine('Authorization'));
                $this->assertSame('application/json', $request->getHeaderLine('Content-Type'));

                $decoded = json_decode((string) $request->getBody(), true);
                $this->assertSame([
                    'to' => self::TO_EMAIL,
                    'from' => 'Acme <'.self::FROM_EMAIL.'>',
                    'subject' => self::SUBJECT,
                    'body' => self::CONTENT,
                ], $decoded);

                return true;
            }))
            ->willReturn(new Response(200, [], json_encode(['success' => true, 'emailSendId' => 'send_123'])));

        $sender = new SequenzyEmailSender($httpClient, new Configuration('Parthenon', 'test@example.com'), 'seq_live_test_key');
        $sender->send($message);
    }

    public function testSendsTemplateWithAttachment(): void
    {
        $attachment = new Attachment('invoice.txt', 'hello-bytes');

        $httpClient = $this->createMock(ClientInterface::class);
        $message = $this->createMock(EmailInterface::class);

        $message->method('isTemplate')->willReturn(true);
        $message->method('getFromAddress')->willReturn(null);
        $message->method('getFromName')->willReturn(null);
        $message->method('getToAddress')->willReturn(self::TO_EMAIL);
        $message->method('getTemplateName')->willReturn(self::TEMPLATE_NAME);
        $message->method('getTemplateVariables')->willReturn(self::TEMPLATE_ARRAY);
        $message->method('getAttachments')->willReturn([$attachment]);

        $httpClient->expects($this->once())
            ->method('sendRequest')
            ->with($this->callback(function (RequestInterface $request): bool {
                $decoded = json_decode((string) $request->getBody(), true);
                $this->assertSame([
                    'to' => self::TO_EMAIL,
                    'from' => 'Parthenon <test@example.com>',
                    'slug' => self::TEMPLATE_NAME,
                    'variables' => self::TEMPLATE_ARRAY,
                    'attachments' => [
                        [
                            'filename' => 'invoice.txt',
                            'content' => base64_encode('hello-bytes'),
                        ],
                    ],
                ], $decoded);

                return true;
            }))
            ->willReturn(new Response(200, [], json_encode(['success' => true, 'emailSendId' => 'send_456'])));

        $sender = new SequenzyEmailSender($httpClient, new Configuration('Parthenon', 'test@example.com'), 'seq_live_test_key');
        $sender->send($message);
    }

    public function testThrowsUnableToSendMessageExceptionOnApiError(): void
    {
        $httpClient = $this->createMock(ClientInterface::class);
        $message = $this->createMock(EmailInterface::class);

        $message->method('isTemplate')->willReturn(false);
        $message->method('getToAddress')->willReturn(self::TO_EMAIL);
        $message->method('getSubject')->willReturn(self::SUBJECT);
        $message->method('getContent')->willReturn(self::CONTENT);
        $message->method('getAttachments')->willReturn([]);

        $httpClient->expects($this->once())
            ->method('sendRequest')
            ->willReturn(new Response(401, [], json_encode(['success' => false, 'error' => 'Invalid API key'])));

        $sender = new SequenzyEmailSender($httpClient, new Configuration('Parthenon', 'test@example.com'), 'seq_live_secret_value');

        try {
            $sender->send($message);
            $this->fail('Expected UnableToSendMessageException to be thrown');
        } catch (UnableToSendMessageException $e) {
            $this->assertStringContainsString('401', $e->getMessage());
            $this->assertStringContainsString('Invalid API key', $e->getMessage());
            $this->assertStringNotContainsString('seq_live_secret_value', $e->getMessage());
        }
    }

    public function testRejectsPlaceholderOrEmptyApiKey(): void
    {
        $httpClient = $this->createMock(ClientInterface::class);
        $httpClient->expects($this->never())->method('sendRequest');
        $message = $this->createMock(EmailInterface::class);

        $sender = new SequenzyEmailSender($httpClient, new Configuration('Parthenon', 'test@example.com'), 'please-set-api-key');

        $this->expectException(UnableToSendMessageException::class);
        $sender->send($message);
    }

    public function testNotificationDiModuleWiresSequenzyProvider(): void
    {
        $module = new \Parthenon\DependencyInjection\Modules\Notification();
        $container = new \Symfony\Component\DependencyInjection\ContainerBuilder();
        $module->handleDefaultParameters($container);
        $module->handleConfiguration([
            'notification' => [
                'enabled' => true,
                'email' => [
                    'provider' => 'sequenzy',
                    'send_via_queue' => false,
                    'sequenzy' => [
                        'api_key' => 'seq_live_di_test',
                    ],
                ],
            ],
        ], $container);

        $this->assertSame('seq_live_di_test', $container->getParameter('parthenon_notification_email_sequenzy_api_key'));
        $this->assertSame(
            SequenzyEmailSender::class,
            (string) $container->getAlias(\Parthenon\Notification\EmailSenderInterface::class)
        );
    }

    public function testNotificationDiModuleRejectsMissingSequenzyApiKey(): void
    {
        $module = new \Parthenon\DependencyInjection\Modules\Notification();
        $container = new \Symfony\Component\DependencyInjection\ContainerBuilder();
        $module->handleDefaultParameters($container);

        $this->expectException(\Parthenon\Common\Exception\ParameterNotSetException::class);
        $module->handleConfiguration([
            'notification' => [
                'enabled' => true,
                'email' => [
                    'provider' => 'sequenzy',
                    'send_via_queue' => false,
                ],
            ],
        ], $container);
    }
}
