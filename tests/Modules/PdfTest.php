<?php

declare(strict_types=1);

namespace Gotenberg\Test\Modules;

use Closure;
use Gotenberg\Gotenberg;
use Gotenberg\Modules\Pdf;
use Gotenberg\Permission;
use Gotenberg\Profile;
use Gotenberg\Stage;
use Gotenberg\Stream;
use Gotenberg\Test\Helpers\Dummies\DummyIndex;
use Gotenberg\Test\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\RequestInterface;

final class PdfTest extends TestCase
{
    /** @param Closure(Pdf, Stream, bool): RequestInterface $build */
    #[Test]
    #[DataProvider('provideRepeatedRoutes')]
    public function it_keeps_route_inputs_local_to_each_request(
        Closure $build,
        string $route,
        string|null $oldField = null,
    ): void {
        $builder = Gotenberg::pdf('https://my.url')->password('secret');
        $first   = $build($builder, Stream::string('first.pdf', 'First PDF'), true);
        $second  = $build($builder, Stream::string('second.pdf', 'Second PDF'), false);

        $this->assertRequest($first, '/forms/pdf/' . $route, [['password', 'secret']], [
            ['files', 'first.pdf', 'First PDF'],
        ]);
        $this->assertRequest($second, '/forms/pdf/' . $route, [['password', 'secret']], [
            ['files', 'second.pdf', 'Second PDF'],
        ]);

        $body = (string) $second->getBody();
        $this->assertStringNotContainsString('filename="first.pdf"', $body);
        if ($oldField === null) {
            return;
        }

        $this->assertStringNotContainsString($oldField, $body);
    }

    /** @return iterable<string, array{Closure(Pdf, Stream, bool): RequestInterface, string, 2?: string}> */
    public static function provideRepeatedRoutes(): iterable
    {
        foreach (['pipe', 'info', 'metadata', 'bookmarks', 'attachments'] as $route) {
            yield $route => [
                (static fn (Pdf $builder, Stream $pdf): RequestInterface => $builder->{$route}($pdf)),
                $route,
            ];
        }

        yield 'form' => [
            (static fn (Pdf $builder, Stream $pdf, bool $first): RequestInterface => $builder->form($first ? '1-2' : null, $pdf)),
            'form',
            'name="pages"',
        ];

        yield 'validate' => [
            (static fn (Pdf $builder, Stream $pdf, bool $first): RequestInterface => $builder->validate($first ? Profile::PdfA2b : Profile::PdfA3b, $pdf)),
            'validate',
            'PDF/A-2b',
        ];
    }

    #[Test]
    public function it_keeps_single_stage_fields_and_files_local_to_each_request(): void
    {
        $builder = Gotenberg::pdf('https://my.url')
            ->stages(Stage::attach(Stream::string('appendix.txt', 'Appendix')));
        $first   = $builder->run(
            Stage::stampPdf(Stream::string('stamp.pdf', 'First stamp'), sourcePage: 2),
            Stream::string('first.pdf', 'First PDF'),
        );
        $second  = $builder->run(
            Stage::stampPdf(Stream::string('stamp.pdf', 'Second stamp')),
            Stream::string('second.pdf', 'Second PDF'),
        );

        $this->assertRequest($first, '/forms/pdf/stamp-pdf', [['sourcePage', '2']], [
            ['files', 'stamp.pdf', 'First stamp'],
            ['files', 'first.pdf', 'First PDF'],
        ]);
        $second->getBody()->rewind();
        $this->assertRequest($second, '/forms/pdf/stamp-pdf', files: [
            ['files', 'stamp.pdf', 'Second stamp'],
            ['files', 'second.pdf', 'Second PDF'],
            ['files', 'appendix.txt', 'Appendix'],
        ]);

        $body = (string) $second->getBody();
        $this->assertStringNotContainsString('First stamp', $body);
        $this->assertStringNotContainsString('filename="first.pdf"', $body);
        $this->assertStringNotContainsString('name="sourcePage"', $body);
    }

    #[Test]
    public function it_keeps_single_stage_merge_ordering_local_to_each_request(): void
    {
        $builder = Gotenberg::pdf('https://my.url')->index(new DummyIndex());
        $first   = $builder->run(Stage::merge(), Stream::string('first.pdf', 'First PDF'));
        $second  = $builder->pipe(Stream::string('second.pdf', 'Second PDF'));

        $this->assertRequest($first, '/forms/pdf/merge', files: [['files', '0_first.pdf', 'First PDF']]);
        $this->assertRequest($second, '/forms/pdf/pipe', files: [['files', 'second.pdf', 'Second PDF']]);
        $this->assertStringNotContainsString('filename="0_first.pdf"', (string) $second->getBody());
    }

    /**
     * @param Closure(): RequestInterface                                   $build
     * @param list<array{0: string, 1: string}>                             $values
     * @param list<array{0: string, 1: string, 2: string, 3?: string|null}> $files
     */
    #[Test]
    #[DataProvider('provideRequestData')]
    public function it_creates_a_valid_request(Closure $build, string $endpoint, array $values, array $files = []): void
    {
        $this->assertRequest($build(), $endpoint, $values, $files);
    }

    /** @return iterable<string, array{0: Closure(): RequestInterface, 1: string, 2: list<array{0: string, 1: string}>, 3?: list<array{0: string, 1: string, 2: string, 3?: string|null}>}> */
    public static function provideRequestData(): iterable
    {
        yield 'pipe' => [
            (static fn (): RequestInterface => Gotenberg::pdf('https://my.url')
                ->index(new DummyIndex())
                ->stages(
                    Stage::merge(),
                    Stage::stampText('DRAFT'),
                    Stage::stampPdf(Stream::string('letterhead.pdf', 'Letterhead content')),
                )
                ->pipe(Stream::string('report.pdf', 'Report content'), Stream::string('annex.pdf', 'Annex content'))),
            '/forms/pdf/pipe',
            [['stages', '[{"op":"merge"},{"op":"stamp-text","text":"DRAFT"},{"op":"stamp-pdf","source":"letterhead.pdf"}]']],
            [
                ['files', 'letterhead.pdf', 'Letterhead content', 'application/pdf'],
                ['files', '0_report.pdf', 'Report content', 'application/pdf'],
                ['files', '1_annex.pdf', 'Annex content', 'application/pdf'],
            ],
        ];

        yield 'pipe uploads a file read by several stages once' => [
            (static fn (): RequestInterface => Gotenberg::pdf('https://my.url')
                ->stages(
                    Stage::stampPdf(Stream::string('stamps.pdf', 'Stamps content'), sourcePage: 1, pages: '1'),
                    Stage::stampPdf(Stream::string('stamps.pdf', 'Stamps content'), sourcePage: 2, pages: '4'),
                )
                ->pipe(Stream::string('report.pdf', 'Report content'))),
            '/forms/pdf/pipe',
            [['stages', '[{"op":"stamp-pdf","source":"stamps.pdf","sourcePage":1,"pages":"1"},{"op":"stamp-pdf","source":"stamps.pdf","sourcePage":2,"pages":"4"}]']],
            [
                ['files', 'stamps.pdf', 'Stamps content', 'application/pdf'],
                ['files', 'report.pdf', 'Report content', 'application/pdf'],
            ],
        ];

        yield 'pipe failing on a limit' => [
            (static fn (): RequestInterface => Gotenberg::pdf('https://my.url')
                ->failOnLimitReached()
                ->stages(Stage::flattenTransparency())
                ->pipe(Stream::string('report.pdf', 'Report content'))),
            '/forms/pdf/pipe',
            [['failOnLimitReached', 'true'], ['stages', '[{"op":"flatten-transparency"}]']],
            [['files', 'report.pdf', 'Report content', 'application/pdf']],
        ];

        yield 'pipe without merge keeps the names' => [
            (static fn (): RequestInterface => Gotenberg::pdf('https://my.url')
                ->stages(Stage::splitEvery(1))
                ->pipe(Stream::string('report.pdf', 'Report content'))),
            '/forms/pdf/pipe',
            [['stages', '[{"op":"split","every":1}]']],
            [['files', 'report.pdf', 'Report content', 'application/pdf']],
        ];

        yield 'run merge' => [
            (static fn (): RequestInterface => Gotenberg::pdf('https://my.url')
                ->index(new DummyIndex())
                ->run(Stage::merge(), Stream::string('b.pdf', 'B content'), Stream::string('a.pdf', 'A content'))),
            '/forms/pdf/merge',
            [],
            [
                ['files', '0_b.pdf', 'B content', 'application/pdf'],
                ['files', '1_a.pdf', 'A content', 'application/pdf'],
            ],
        ];

        yield 'run stamp image' => [
            (static fn (): RequestInterface => Gotenberg::pdf('https://my.url')
                ->run(
                    Stage::stampImage(Stream::string('logo.png', 'Logo content'), pages: '1', opacity: 0.5),
                    Stream::string('report.pdf', 'Report content'),
                )),
            '/forms/pdf/stamp-image',
            [
                ['image', 'logo.png'],
                ['pages', '1'],
                ['opacity', '0.5'],
            ],
            [
                ['files', 'logo.png', 'Logo content', 'image/png'],
                ['files', 'report.pdf', 'Report content', 'application/pdf'],
            ],
        ];

        yield 'run encrypt' => [
            (static fn (): RequestInterface => Gotenberg::pdf('https://my.url')
                ->run(Stage::encrypt('user', deny: [Permission::Print]), Stream::string('report.pdf', 'Report content'))),
            '/forms/pdf/encrypt',
            [
                ['userPassword', 'user'],
                ['permissions', '{"print":false}'],
            ],
            [['files', 'report.pdf', 'Report content', 'application/pdf']],
        ];

        foreach (['info', 'metadata', 'bookmarks', 'attachments'] as $route) {
            yield $route => [
                (static fn (): RequestInterface => Gotenberg::pdf('https://my.url')
                    ->password('secret')
                    ->{$route}(Stream::string('report.pdf', 'Report content'))),
                '/forms/pdf/' . $route,
                [['password', 'secret']],
                [['files', 'report.pdf', 'Report content', 'application/pdf']],
            ];
        }

        yield 'form' => [
            (static fn (): RequestInterface => Gotenberg::pdf('https://my.url')->form('1-2', Stream::string('fields.pdf', 'Form content'))),
            '/forms/pdf/form',
            [['pages', '1-2']],
            [['files', 'fields.pdf', 'Form content', 'application/pdf']],
        ];

        yield 'validate a profile' => [
            (static fn (): RequestInterface => Gotenberg::pdf('https://my.url')->validate(Profile::PdfA3b, Stream::string('invoice.pdf', 'Invoice content'))),
            '/forms/pdf/validate',
            [['profile', 'PDF/A-3b']],
            [['files', 'invoice.pdf', 'Invoice content', 'application/pdf']],
        ];

        yield 'validate a pair of profiles' => [
            (static fn (): RequestInterface => Gotenberg::pdf('https://my.url')->validate([Profile::PdfA2b, Profile::PdfUa1], Stream::string('archive.pdf', 'Archive content'))),
            '/forms/pdf/validate',
            [['profile', '["PDF\/A-2b","PDF\/UA-1"]']],
            [['files', 'archive.pdf', 'Archive content', 'application/pdf']],
        ];
    }
}
