<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Entity\Booking;
use App\Entity\Material;
use App\Entity\User;
use PHPUnit\Framework\TestCase;

/**
 * Quién puede anular una reserva según el día: lo ya pasado es historia y solo lo borra un admin.
 */
final class BookingCancelTest extends TestCase
{
    private const TODAY = '2026-12-13';

    /** Una reserva propia de hoy o futura se anula; la de otra persona, no. */
    public function testOwnerCancelsTodayAndFutureButNotSomeoneElses(): void
    {
        $owner = $this->person('Mercedes');
        $other = $this->person('Francisco');

        foreach (['2026-12-13', '2026-12-15'] as $day) {
            $booking = $this->booking($owner, $day);
            self::assertTrue($booking->mayBeCancelledBy($owner, false, new \DateTimeImmutable(self::TODAY)), $day);
            self::assertFalse($booking->mayBeCancelledBy($other, false, new \DateTimeImmutable(self::TODAY)), $day);
        }
    }

    /** Una reserva de un día pasado no la anula ni su dueña. */
    public function testOwnerCannotCancelAPastBooking(): void
    {
        $owner = $this->person('Mercedes');

        self::assertFalse($this->booking($owner, '2026-12-10')->mayBeCancelledBy($owner, false, new \DateTimeImmutable(self::TODAY)));
    }

    /** Un admin anula cualquiera, pasada o ajena. */
    public function testAdminCancelsAnything(): void
    {
        $admin = $this->person('Admin');
        $today = new \DateTimeImmutable(self::TODAY);

        self::assertTrue($this->booking($this->person('Mercedes'), '2026-12-10')->mayBeCancelledBy($admin, true, $today));
        self::assertTrue($this->booking($this->person('Mercedes'), '2026-12-15')->mayBeCancelledBy($admin, true, $today));
    }

    private function booking(User $owner, string $day): Booking
    {
        return Booking::forMaterial($owner, (new Material())->setName('Radio'), new \DateTimeImmutable($day), 1, 'Prueba');
    }

    private function person(string $name): User
    {
        return (new User())->setFullName($name.' Test')->setEmail(strtolower($name).'@centro.test');
    }
}
