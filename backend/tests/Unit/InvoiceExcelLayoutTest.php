<?php

namespace Tests\Unit;

use App\Support\InvoiceExcelLayout;
use PHPUnit\Framework\TestCase;

class InvoiceExcelLayoutTest extends TestCase
{
    public function test_normalizes_known_levels(): void
    {
        $this->assertSame('P1', InvoiceExcelLayout::normalizeLevel(' p1 '));
        $this->assertSame('Primary', InvoiceExcelLayout::normalizeLevel('PRIMARY'));
        $this->assertNull(InvoiceExcelLayout::normalizeLevel('P3'));
        $this->assertNull(InvoiceExcelLayout::normalizeLevel(''));
    }

    public function test_default_terms_follow_level(): void
    {
        $this->assertSame(4, InvoiceExcelLayout::defaultTerms('P1'));
        $this->assertSame(6, InvoiceExcelLayout::defaultTerms('P2'));
        $this->assertSame(4, InvoiceExcelLayout::defaultTerms('K1'));
        $this->assertSame(8, InvoiceExcelLayout::defaultTerms('K2'));
        $this->assertSame(5, InvoiceExcelLayout::defaultTerms('Primary'));
    }

    public function test_normalizes_percent_fraction_and_points(): void
    {
        $this->assertSame(30.0, InvoiceExcelLayout::normalizePercent(0.3));
        $this->assertSame(30.0, InvoiceExcelLayout::normalizePercent(30));
        $this->assertSame(0.0, InvoiceExcelLayout::normalizePercent(0));
        $this->assertSame(0.0, InvoiceExcelLayout::normalizePercent(-1));
    }

    public function test_calculates_discount_fraction(): void
    {
        $this->assertSame(0.25, InvoiceExcelLayout::discountFraction(250000, 1000000));
        $this->assertSame(1.0, InvoiceExcelLayout::discountFraction(2000000, 1000000));
        $this->assertSame(0.0, InvoiceExcelLayout::discountFraction(100, 0));
    }

    public function test_returns_status_labels(): void
    {
        $this->assertSame('Lunas', InvoiceExcelLayout::statusLabel('paid'));
        $this->assertSame('Sebagian', InvoiceExcelLayout::statusLabel('partial'));
        $this->assertSame('Belum Lunas', InvoiceExcelLayout::statusLabel('unpaid'));
        $this->assertSame('Belum Lunas', InvoiceExcelLayout::statusLabel(null));
    }

    public function test_returns_item_status_labels(): void
    {
        $this->assertSame('Lunas', InvoiceExcelLayout::itemStatusLabel(0, 0));
        $this->assertSame('Lunas', InvoiceExcelLayout::itemStatusLabel(1000, 1000));
        $this->assertSame('Belum Lunas', InvoiceExcelLayout::itemStatusLabel(1000, 0));
        $this->assertSame('Sebagian', InvoiceExcelLayout::itemStatusLabel(1000, 500));
    }

    public function test_builds_spp_description_with_year(): void
    {
        $this->assertSame('SPP Juli 2026', InvoiceExcelLayout::sppDescription('SPP Juli', '2026-07-01'));
        $this->assertSame('SPP Agustus 2027', InvoiceExcelLayout::sppDescription('Agustus', '2027-08-01'));
        $this->assertSame('SPP Juli 2026', InvoiceExcelLayout::sppDescription('SPP Juli 2026', '2027-08-01'));
    }

    public function test_levels_from_request_preserves_canonical_order(): void
    {
        $this->assertSame(['P1', 'P2', 'K1', 'K2', 'Primary'], InvoiceExcelLayout::levelsFromRequest(null));
        $this->assertSame(['P2', 'Primary'], InvoiceExcelLayout::levelsFromRequest('Primary,P2'));
        $this->assertSame(['P1', 'P2', 'K1', 'K2', 'Primary'], InvoiceExcelLayout::levelsFromRequest('unknown'));
    }
}
