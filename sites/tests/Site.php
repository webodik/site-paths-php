<?php

declare(strict_types=1);

namespace SitePaths\Sites;

use RuntimeException;

require_once __DIR__ . '/../who.php';

/** One of the small sites behind PHP's own server, for as long as a test asks it. */
final class Site
{
    /** Two of the staff's routes that every small site has. */
    public const ROUTES = ['/admin/users', '/admin/export.csv'];

    private int $port;

    /** @var resource */
    private $server;

    /** @var resource */
    private $said;

    private string $writes;

    /**
     * @param string $wall `on`, `off`, or another way a site knows to stand its wall.
     * @param array<string, string> $more What else the site is told as it starts.
     */
    public function __construct(private readonly string $name, string $wall, array $more = [])
    {
        $free = stream_socket_server('tcp://127.0.0.1:0');
        $this->port = (int) substr(strrchr(stream_socket_get_name($free, false), ':'), 1);
        fclose($free);
        // What a site writes as it runs, its sessions among it.
        $this->writes = sys_get_temp_dir() . '/site-' . bin2hex(random_bytes(6));
        foreach (['framework/sessions', 'framework/views', 'framework/cache/data', 'logs'] as $folder) {
            mkdir("$this->writes/$folder", recursive: true);
        }
        $this->said = tmpfile();
        // What a site is told here stands before whatever whoever runs
        // the tests has set for themselves.
        $environment = $more + [
            'WALL' => $wall,
            'SITE_STORAGE' => $this->writes,
            'APP_KEY' => 'base64:' . base64_encode(random_bytes(32)),
            'APP_ENV' => 'production',
            'APP_DEBUG' => 'false',
            'LOG_CHANNEL' => 'stderr',
            'SESSION_DRIVER' => 'file',
            'APP_SERVICES_CACHE' => "$this->writes/services.php",
            'APP_PACKAGES_CACHE' => "$this->writes/packages.php",
        ] + getenv();
        // Every request goes to the site, as a web server's rule sends it.
        $command = [PHP_BINARY, '-S', "127.0.0.1:$this->port", 'public/index.php'];
        $this->server = proc_open($command, [['file', '/dev/null', 'r'], $this->said, $this->said], $pipes, dirname(__DIR__) . "/$name", $environment);
        for ($tried = 0; $tried < 100; $tried++) {
            $up = @fsockopen('127.0.0.1', $this->port, timeout: 0.2);
            if ($up !== false) {
                fclose($up);

                return;
            }
            usleep(100_000);
        }
        throw new RuntimeException("the site on $name did not come up: " . $this->log());
    }

    public function __destruct()
    {
        proc_terminate($this->server);
        proc_close($this->server);
        fclose($this->said);
        exec('rm -rf ' . escapeshellarg($this->writes));
    }

    public function address(): string
    {
        return "http://127.0.0.1:$this->port";
    }

    /** How many sessions the site has made so far. */
    public function sessions(): int
    {
        return count(glob("$this->writes/framework/sessions/*"));
    }

    /** What the server and the site wrote as they ran. */
    public function log(): string
    {
        return (string) file_get_contents(stream_get_meta_data($this->said)['uri']);
    }

    /**
     * Asks for a path exactly as it is written here, which no client
     * that tidies an address would send.
     *
     * @return array{status: int, body: string, caches: list<string>, location: ?string, cookies: list<string>}
     */
    public function asked(string $path, ?string $cookie = null): array
    {
        $socket = fsockopen('127.0.0.1', $this->port, timeout: 10);
        fwrite($socket, "GET $path HTTP/1.1\r\nHost: 127.0.0.1:$this->port\r\nConnection: close\r\n" . ($cookie === null ? '' : "Cookie: $cookie\r\n") . "\r\n");
        [$head, $body] = explode("\r\n\r\n", (string) stream_get_contents($socket), 2) + [1 => ''];
        fclose($socket);
        $lines = explode("\r\n", $head);
        $said = ['cache-control' => [], 'location' => [], 'set-cookie' => []];
        foreach (array_slice($lines, 1) as $line) {
            [$name, $value] = explode(':', $line, 2);
            $said[strtolower($name)][] = trim($value);
        }
        // What is said of caches, whatever order a framework writes it in.
        $caches = array_map('trim', explode(',', implode(',', $said['cache-control'])));
        sort($caches);

        return [
            'status' => (int) explode(' ', $lines[0])[1],
            'body' => $body,
            'caches' => array_values(array_filter($caches)),
            'location' => $said['location'][0] ?? null,
            'cookies' => array_map(static fn (string $set): string => explode(';', $set)[0], $said['set-cookie']),
        ];
    }

    /**
     * What a caller sends who signed in as the staff, as a customer or
     * as another customer.
     * The site on Laravel signs a caller in to its own session; the
     * others read the cookie as it is.
     */
    public function cookie(string $who): string
    {
        if ($this->name !== 'laravel') {
            return 'session=of-' . ['staff' => 'the-staff', 'customer' => 'a-customer', 'another' => 'another-customer'][$who];
        }
        foreach ($this->asked("/sign-in/$who")['cookies'] as $cookie) {
            if (str_contains($cookie, 'session=')) {
                return $cookie;
            }
        }
        throw new RuntimeException('the site on Laravel set no session: ' . $this->log());
    }

    /**
     * What a caller sends whom the site on Laravel remembers, and who
     * has no session left.
     */
    public function remembered(string $who): string
    {
        foreach ($this->asked("/sign-in/$who")['cookies'] as $cookie) {
            if (str_starts_with($cookie, 'remember_')) {
                return $cookie;
            }
        }
        throw new RuntimeException('the site on Laravel remembered nobody: ' . $this->log());
    }

    /**
     * Runs the one check there is, as a stranger, a customer and the
     * staff: how it ended and what it said.
     *
     * @param list<string> $check The command of the check.
     * @return array{int, string}
     */
    public function checked(array $check): array
    {
        $told = ['--url', $this->address(), '--under', '/admin', '--customer-can', '/account', '--rounds', '8', '--timing', 'warn'];
        foreach (self::ROUTES as $route) {
            array_push($told, '--has', $route);
        }
        $environment = getenv() + ['WALL_STAFF' => 'cookie: ' . $this->cookie('staff'), 'WALL_CUSTOMER' => 'cookie: ' . $this->cookie('customer')];
        $run = proc_open([...$check, ...$told], [['file', '/dev/null', 'r'], ['pipe', 'w'], ['redirect', 1]], $pipes, null, $environment);
        $said = (string) stream_get_contents($pipes[1]);

        return [proc_close($run), $said];
    }

    /**
     * Runs the check at one customer's order, held against numbers no
     * order has: its owner as the caller who is let in, the other
     * customer as the one who is not.
     *
     * @param list<string> $check The command of the check.
     * @return array{int, string}
     */
    public function checkedAtAnOrder(array $check, string $number, string $owner, string $other): array
    {
        $told = ['--url', $this->address(), '--under', '/orders', '--customer-can', '/account', '--rounds', '8', '--timing', 'warn',
            '--has', "/orders/$number", '--shows', ORDERS[$number][1]];
        foreach (NO_ORDERS as $name) {
            array_push($told, '--has-not', $name);
        }
        $environment = getenv() + ['WALL_STAFF' => 'cookie: ' . $this->cookie($owner), 'WALL_CUSTOMER' => 'cookie: ' . $this->cookie($other)];
        $run = proc_open([...$check, ...$told], [['file', '/dev/null', 'r'], ['pipe', 'w'], ['redirect', 1]], $pipes, null, $environment);
        $said = (string) stream_get_contents($pipes[1]);

        return [proc_close($run), $said];
    }
}
