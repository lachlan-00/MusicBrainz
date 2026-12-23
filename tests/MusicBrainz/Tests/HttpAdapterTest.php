<?php

namespace MusicBrainz\Tests;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ServerException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use MusicBrainz\Exception;
use MusicBrainz\HttpAdapters\AbstractHttpAdapter;
use MusicBrainz\HttpAdapters\FakeSleep;
use MusicBrainz\HttpAdapters\GuzzleHttpAdapter;
use MusicBrainz\HttpAdapters\RequestsHttpAdapter;
use MusicBrainz\MusicBrainz;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use WpOrg\Requests\Capability;
use WpOrg\Requests\Exception as RequestsException;
use WpOrg\Requests\Requests;

class HttpAdapterTest extends TestCase
{
    private const OPTIONS = ['user-agent' => 'MusicBrainz tests'];

    /** @var array<string, string> */
    private array $transport;

    protected function setUp(): void
    {
        $this->transport    = Requests::$transport;
        FakeSleep::$seconds = 0;
        FakeTransport::reset();

        foreach ([true, false] as $ssl) {
            Requests::$transport[serialize([Capability::SSL => $ssl])] = FakeTransport::class;
        }
    }

    protected function tearDown(): void
    {
        Requests::$transport = $this->transport;
    }

    private static function adapter(string $name, int $status, string $body): AbstractHttpAdapter
    {
        if ($name === 'requests') {
            FakeTransport::$status = $status;
            FakeTransport::$body   = $body;

            return new RequestsHttpAdapter();
        }

        // http_errors is off so the adapter sees the response instead of a Guzzle exception
        return new GuzzleHttpAdapter(self::guzzle($status, $body, ['http_errors' => false]));
    }

    /**
     * @param array<string, mixed> $config
     */
    private static function guzzle(int $status, string $body, array $config = []): Client
    {
        return new Client($config + [
            'handler' => HandlerStack::create(new MockHandler([new Response($status, [], $body)])),
        ]);
    }

    /**
     * @return array<string, array{0: string, 1: bool, 2: int, 3: string, 4: string}>
     */
    public static function unusableResponseProvider(): array
    {
        $html     = '<html>503 Service Temporarily Unavailable</html>';
        $failed   = '/^MusicBrainz request failed with HTTP status ';
        $invalid  = '/^MusicBrainz sent an invalid response with HTTP status ';
        $control  = (string) json_encode(['error' => "busy\r\n\x1b[31mfake\x00 log\n"]);
        $long     = (string) json_encode(['error' => str_repeat('é', 5000)]);
        $unusable = [
            'html 500' => [500, $html, $failed . '500$/D'],
            'html 502' => [502, $html, $failed . '502$/D'],
            'html 503' => [503, $html, $failed . '503$/D'],
            'html 504' => [504, $html, $failed . '504$/D'],
            'json 503' => [503, '{"error":"The server is busy."}', $failed . '503: The server is busy\.$/D'],
            'json 429' => [429, '{"error":"Too many requests"}', $failed . '429: Too many requests$/D'],
            'json 503 without error' => [503, '{"message":"busy"}', $failed . '503$/D'],
            'json 503 null error' => [503, '{"error":null}', $failed . '503$/D'],
            'json 503 empty error' => [503, '{"error":""}', $failed . '503$/D'],
            'json 503 object error' => [503, '{"error":{"code":503}}', $failed . '503$/D'],
            'json 503 control characters' => [503, $control, $failed . '503: busy \[31mfake  log$/D'],
            'json 503 long error' => [503, $long, $failed . '503: é{200}\.\.\.$/Du'],
            'html 404' => [404, $html, $invalid . '404: Syntax error/'],
            'empty 200' => [200, '', $invalid . '200: Syntax error/'],
            'truncated 200' => [200, '{"name":"Nir', $invalid . '200: Control character error/'],
            'invalid utf-8 200' => [200, "{\"name\":\"\xff\"}", $invalid . '200: Malformed UTF-8/'],
            'scalar 200' => [200, '"busy"', $invalid . '200: expected a JSON object or array$/D'],
        ];

        $cases = [];
        foreach (['requests', 'guzzle'] as $name) {
            foreach (['object' => false, 'array' => true] as $type => $returnArray) {
                foreach ($unusable as $label => $case) {
                    $cases[$name . ' ' . $type . ' ' . $label] = [$name, $returnArray, ...$case];
                }
            }
        }

        return $cases;
    }

    #[DataProvider('unusableResponseProvider')]
    public function testAnUnusableResponseThrowsWithTheStatusAsItsCode(
        string $name,
        bool $returnArray,
        int $status,
        string $body,
        string $message,
    ): void {
        try {
            self::adapter($name, $status, $body)->call('artist/x', [], self::OPTIONS, false, $returnArray);
            static::fail('No exception was thrown');
        } catch (Exception $exception) {
            static::assertSame($status, $exception->getCode());
            static::assertMatchesRegularExpression($message, $exception->getMessage());
        }

        static::assertSame(1, FakeSleep::$seconds);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function adapterProvider(): array
    {
        return ['requests' => ['requests'], 'guzzle' => ['guzzle']];
    }

    #[DataProvider('adapterProvider')]
    public function testASuccessfulResponseIsDecoded(string $name): void
    {
        $result = self::adapter($name, 200, '{"name":"Nirvana"}')->call('artist/x', [], self::OPTIONS, false, true);

        static::assertSame(['name' => 'Nirvana'], $result);
        static::assertSame(1, FakeSleep::$seconds);
        static::assertSame($name === 'requests' ? 1 : 0, FakeTransport::$calls);
    }

    #[DataProvider('adapterProvider')]
    public function testAnEmptyArrayIsAValidResponse(string $name): void
    {
        static::assertSame([], self::adapter($name, 200, '[]')->call('artist/x', [], self::OPTIONS));
    }

    /**
     * Callers read the error property to tell an unknown MBID from a failed request
     */
    #[DataProvider('adapterProvider')]
    public function testAClientErrorObjectIsStillReturned(string $name): void
    {
        foreach ([400, 404, 499] as $status) {
            $result = self::adapter($name, $status, '{"error":"Not Found"}')->call('artist/x', [], self::OPTIONS);

            static::assertEquals((object) ['error' => 'Not Found'], $result);
        }
    }

    public function testAConnectionFailureThrowsALibraryExceptionAndKeepsTheThrottle(): void
    {
        FakeTransport::$failure = new RequestsException('cURL error 28: timed out', 'curlerror');

        try {
            (new RequestsHttpAdapter())->call('artist/x', [], self::OPTIONS);
            static::fail('No exception was thrown');
        } catch (Exception $exception) {
            static::assertSame('MusicBrainz request failed: cURL error 28: timed out', $exception->getMessage());
            static::assertSame(0, $exception->getCode());
            static::assertSame(FakeTransport::$failure, $exception->getPrevious());
        }

        static::assertSame(1, FakeSleep::$seconds);
    }

    /**
     * With its default options, Guzzle throws its own documented exception before the adapter gets a response
     */
    public function testGuzzleKeepsItsOwnExceptionByDefaultAndTheThrottle(): void
    {
        try {
            (new GuzzleHttpAdapter(self::guzzle(503, 'busy')))->call('artist/x', [], self::OPTIONS);
            static::fail('No exception was thrown');
        } catch (ServerException $exception) {
            static::assertSame(503, $exception->getCode());
        }

        static::assertSame(1, FakeSleep::$seconds);
    }

    public function testALookupThrowsWhenTheServerIsUnavailable(): void
    {
        $this->expectException(Exception::class);
        $this->expectExceptionCode(503);

        (new MusicBrainz(self::adapter('requests', 503, 'Service Unavailable')))
            ->lookup('artist', '5b11f4ce-a62d-471e-81fc-a69a8278c7da');
    }
}
