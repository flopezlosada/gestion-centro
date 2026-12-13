<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\AcademicYear;
use App\Entity\Booking;
use App\Entity\Material;
use App\Entity\Role;
use App\Entity\Room;
use App\Entity\ScheduleEntry;
use App\Entity\TimeSlot;
use App\Entity\User;
use App\Enum\Area;
use App\Enum\PermissionLevel;
use App\Enum\RoomKind;
use App\Enum\ScheduleActivityKind;
use App\Enum\TimeSlotKind;
use App\Enum\Weekday;
use App\Util\SchoolYear;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Reservar espacios y material. Lo que de verdad importa aquí es que dos personas no puedan tener la
 * misma cosa a la misma hora — y que quien la tenga sea quien la pidió primero, no quien recargue la
 * pantalla más rápido.
 *
 * Las otras tres reglas que se fijan aquí: no todo espacio se reserva ({@see \App\Entity\Room::$reservable}),
 * el pasado no se reserva, y el seguimiento de la semana es del equipo directivo. Las dos primeras se
 * comprueban en el SERVIDOR y no solo escondiendo el formulario, porque al día viejo y al gimnasio se llega
 * con un enlace o con un POST a mano.
 */
final class BookingTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
    }

    private function user(string $email): User
    {
        $user = (new User())->setFullName(ucfirst(explode('@', $email)[0]).' Test')->setEmail($email);
        $this->em->persist($user);

        return $user;
    }

    private function material(string $name): Material
    {
        $material = (new Material())->setName($name)->setKeptAt('Conserjería');
        $this->em->persist($material);

        return $material;
    }

    /**
     * A catalogued space, with the two flags this test file cares about.
     *
     * @param string   $code       the timetable code
     * @param RoomKind $kind       what kind of space it is
     * @param bool     $reservable whether the centre opens it to bookings
     */
    private function room(string $code, RoomKind $kind, bool $reservable): Room
    {
        $room = (new Room())->setCode($code)->setName($code)->setKind($kind)->setReservable($reservable);
        $this->em->persist($room);

        return $room;
    }

    /**
     * Un día por venir, CALCULADO y no escrito a mano.
     *
     * Todos estos casos reservaban el 15/09/2026, que era futuro cuando se escribieron. Desde que el pasado
     * no se reserva ({@see \App\Controller\BookingController::create()}) una fecha fija es una bomba de
     * relojería: el día que se alcance, la pantalla deja de pintar el formulario, el helper {@see book()} no
     * encuentra el token y TODOS los casos de este fichero fallan a la vez por una razón que no tiene nada
     * que ver con lo que prueban.
     *
     * Los dos lados de la comparación caen en la MISMA zona, y no por casualidad: {@see \App\Kernel} llama a
     * `date_default_timezone_set()` en su constructor, por el que pasa también `KernelTestCase`, así que aquí
     * no hay el desfase CI-en-UTC contra local-en-Madrid que sí muerde a las fechas escritas a mano en otras
     * pantallas. Los treinta días son solo para que la fecha nunca esté cerca del borde.
     *
     * @return string the day, as "YYYY-MM-DD"
     */
    private static function futureDay(): string
    {
        // Un día lectivo (de lunes a viernes): un sábado o domingo no se reserva.
        $day = (new \DateTimeImmutable('today'))->modify('+30 days');

        $weekday = (int) $day->format('N');

        return ($weekday >= 6 ? $day->modify('+'.(8 - $weekday).' days') : $day)->format('Y-m-d');
    }

    /**
     * Sends the booking form for a day and period.
     *
     * @param string $resource the resource key, e.g. "material:3"
     */
    private function book(string $resource, string $day, int $slot, string $purpose = 'Grabación del podcast'): void
    {
        // La hora hay que elegirla ANTES de que el formulario aparezca: sin ?tramo=, la pantalla solo
        // ofrece el selector de hora, no el de recurso — ver templates/booking/index.html.twig.
        $crawler = $this->client->request('GET', '/reservas?fecha='.$day.'&tramo='.$slot);
        $token = (string) $crawler->filter('form[action="/reservas/nueva"] input[name="_token"]')->attr('value');
        $this->client->request('POST', '/reservas/nueva', [
            '_token' => $token,
            'fecha' => $day,
            'tramo' => (string) $slot,
            'recurso' => $resource,
            'motivo' => $purpose,
        ]);
    }

    /**
     * Posts the cells of the grid as the browser would, with a token taken from the screen when none is given.
     *
     * @param list<string> $cells   the cells ticked, as "kind:id:YYYY-MM-DD:slot"
     * @param string|null  $token   a token taken earlier, to reproduce a race
     */
    private function bookCells(array $cells, string $purpose, ?string $token = null): void
    {
        $this->client->request('POST', '/reservas/nueva', [
            '_token' => $token ?? $this->tokenFromScreen(),
            'celdas' => $cells,
            'motivo' => $purpose,
        ]);
    }

    /** The booking token the screen of the day hands out. */
    private function tokenFromScreen(): string
    {
        $crawler = $this->client->request('GET', '/reservas?fecha='.self::futureDay());

        return (string) $crawler->filter('form[action="/reservas/nueva"] input[name="_token"]')->attr('value');
    }

    /**
     * The periods a screen offers for its first row, in order.
     *
     * @return list<string> the period indexes
     */
    private function offeredSlots(Crawler $crawler): array
    {
        $first = $crawler->filter('.bgrid tbody tr')->first();

        return $first->filter('input[name="celdas[]"]')->each(static fn ($box): string => substr((string) $box->attr('value'), (int) strrpos((string) $box->attr('value'), ':') + 1));
    }

    public function testAnybodyCanBookMaterialAndItShowsOnTheDay(): void
    {
        $teacher = $this->user('profe@centro.test');
        $radio = $this->material('Radio');
        $this->em->flush();

        $this->client->loginUser($teacher);
        $this->book('material:'.$radio->getId(), self::futureDay(), 2);

        self::assertResponseRedirects('/reservas?fecha='.self::futureDay());
        $this->em->clear();
        $stored = $this->em->getRepository(Booking::class)->findOneBy(['purpose' => 'Grabación del podcast']);
        self::assertNotNull($stored);
        self::assertSame(2, $stored->getSlotIndex());
        self::assertSame('Radio', $stored->resourceName());
        self::assertSame('profe@centro.test', $stored->getBookedBy()?->getEmail());

        $this->client->request('GET', '/reservas?fecha='.self::futureDay());
        self::assertSelectorTextContains('.bcell--mine', 'Grabación del podcast');
    }

    /**
     * El choque lo impide la base de datos, no una comprobación previa: con un check-then-insert habría
     * una rendija en la que dos personas pidiendo lo mismo a la vez ganarían las dos.
     */
    public function testTheSameThingCannotBeBookedTwiceForTheSamePeriod(): void
    {
        $first = $this->user('primera@centro.test');
        $second = $this->user('segunda@centro.test');
        $radio = $this->material('Radio');
        $this->em->flush();
        $key = 'material:'.$radio->getId();

        // El token se saca ANTES de la primera reserva y se reutiliza para las dos peticiones: es la
        // misma sesión de navegador (loginUser() no la reinicia) y así se reproduce la carrera de
        // verdad — las dos personas cargaron el formulario viendo el recurso libre, y una gana. Sacar
        // el token de la segunda persona DESPUÉS de la primera reserva ya no valdría: a esa hora el
        // recurso ha dejado de ofrecerse y el formulario no se pinta (ver el filtro de disponibilidad).
        $this->client->loginUser($first);
        $crawler = $this->client->request('GET', '/reservas?fecha='.self::futureDay().'&tramo=2');
        $token = (string) $crawler->filter('form[action="/reservas/nueva"] input[name="_token"]')->attr('value');
        $this->client->request('POST', '/reservas/nueva', [
            '_token' => $token,
            'fecha' => self::futureDay(),
            'tramo' => '2',
            'recurso' => $key,
            'motivo' => 'Podcast',
        ]);
        self::assertResponseRedirects();

        $this->client->loginUser($second);
        $this->client->request('POST', '/reservas/nueva', [
            '_token' => $token,
            'fecha' => self::futureDay(),
            'tramo' => '2',
            'recurso' => $key,
            'motivo' => 'Otra cosa',
        ]);
        self::assertResponseRedirects();

        $this->em->clear();
        self::assertCount(1, $this->em->getRepository(Booking::class)->findAll(), 'solo la primera reserva existe');
        self::assertNull($this->em->getRepository(Booking::class)->findOneBy(['purpose' => 'Otra cosa']));

        // Y la segunda persona lee por qué, en vez de encontrarse la pantalla igual sin explicación.
        $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'lo ha reservado otra persona');
    }

    /** La misma cosa a OTRA hora sí: el choque es por tramo, no por día. */
    public function testTheSameThingCanBeBookedForAnotherPeriod(): void
    {
        $teacher = $this->user('profe@centro.test');
        $radio = $this->material('Radio');
        $this->em->flush();
        $key = 'material:'.$radio->getId();

        $this->client->loginUser($teacher);
        $this->book($key, self::futureDay(), 2, 'Podcast a segunda');
        $this->book($key, self::futureDay(), 3, 'Podcast a tercera');

        $this->em->clear();
        self::assertCount(2, $this->em->getRepository(Booking::class)->findAll());
    }

    /**
     * Un espacio que el centro no abre a reservas (laboratorio, taller, gimnasio, pistas) no se ofrece Y
     * tampoco se acepta mandando su id a mano: sin la comprobación del servidor, esconderlo del desplegable
     * sería una sugerencia, no una regla.
     */
    public function testASpaceTheCentreDoesNotOpenToBookingIsNeitherOfferedNorAccepted(): void
    {
        $teacher = $this->user('profe@centro.test');
        $gym = $this->room('GIM', RoomKind::GYM, reservable: false);
        $hall = $this->room('S ACTOS', RoomKind::ASSEMBLY_HALL, reservable: true);
        $this->em->flush();

        $this->client->loginUser($teacher);
        $crawler = $this->client->request('GET', '/reservas?fecha='.self::futureDay().'&tramo=2');

        self::assertCount(0, $crawler->filter('input[value^="room:'.$gym->getId().':"]'), 'el gimnasio no se ofrece');
        self::assertGreaterThan(0, $crawler->filter('input[value^="room:'.$hall->getId().':"]')->count());

        $this->book('room:'.$gym->getId(), self::futureDay(), 2, 'Baloncesto');

        $this->em->clear();
        self::assertNull($this->em->getRepository(Booking::class)->findOneBy(['purpose' => 'Baloncesto']));
        $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'eso no está disponible');
    }

    /**
     * El pasado no se reserva: no hay formulario que enviar y el POST se rechaza igual. Las dos mitades
     * importan — al día viejo se llega con el selector de fecha o con un enlace guardado, así que la
     * comprobación no puede vivir solo en la plantilla.
     */
    public function testThePastCannotBeBooked(): void
    {
        $teacher = $this->user('profe@centro.test');
        $radio = $this->material('Radio');
        $this->em->flush();
        $yesterday = (new \DateTimeImmutable('today'))->modify('-1 day')->format('Y-m-d');

        $this->client->loginUser($teacher);
        $this->client->request('GET', '/reservas?fecha='.$yesterday);

        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('form[action="/reservas/nueva"]', 'un día pasado no ofrece formulario');
        self::assertSelectorTextContains('body', 'Este día ya ha pasado');

        // Y a pelo tampoco, con un token válido tomado de una pantalla que sí lo pinta.
        $crawler = $this->client->request('GET', '/reservas?fecha='.self::futureDay().'&tramo=2');
        $this->client->request('POST', '/reservas/nueva', [
            '_token' => (string) $crawler->filter('form[action="/reservas/nueva"] input[name="_token"]')->attr('value'),
            'fecha' => $yesterday,
            'tramo' => '2',
            'recurso' => 'material:'.$radio->getId(),
            'motivo' => 'Reserva de ayer',
        ]);

        $this->em->clear();
        self::assertNull($this->em->getRepository(Booking::class)->findOneBy(['purpose' => 'Reserva de ayer']));
    }

    /**
     * El seguimiento dice quién cogió qué y cuándo —el rastro de trabajo de cada compañero—, así que exige
     * ESCRITURA en el área Espacios. Un docente cualquiera reserva, pero no audita.
     */
    public function testTrackingNeedsWriteAccessOnSpaces(): void
    {
        $teacher = $this->user('profe@centro.test');
        $this->em->flush();

        $this->client->loginUser($teacher);
        $this->client->request('GET', '/reservas/seguimiento');

        self::assertResponseStatusCodeSame(403);
    }

    /** Con el permiso, la semana entera con día, hora, grupo y quién lo cogió: para eso está la pantalla. */
    public function testTrackingShowsTheWeekWithWhoAndWhichGroup(): void
    {
        $role = (new Role())->setCode('espacios_test')->setName('Prueba de espacios')->setLevel(Area::ESPACIOS, PermissionLevel::WRITE);
        $this->em->persist($role);
        $director = $this->user('direccion@centro.test');
        $director->addAssignedRole($role);
        $teacher = $this->user('profe@centro.test');
        $radio = $this->material('Radio');
        $this->em->flush();

        // Un miércoles fijo, y la semana se ancla en él: así el caso no depende del día en que se ejecute.
        $wednesday = new \DateTimeImmutable('2026-09-16');
        $booking = Booking::forMaterial($teacher, $radio, $wednesday, 2, 'Grabación del podcast');
        $booking->setGroupNames(['2ºB']);
        $this->em->persist($booking);
        $this->em->flush();

        $this->client->loginUser($director);
        $this->client->request('GET', '/reservas/seguimiento?fecha='.$wednesday->format('Y-m-d'));

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('table', 'Radio');
        self::assertSelectorTextContains('table', '2ºB');
        self::assertSelectorTextContains('table', 'Profe Test');
        self::assertSelectorTextContains('table', 'Miércoles 16/09');
    }

    /**
     * Las horas que se ofrecen son los tramos LECTIVOS del centro, con sus índices reales — y si el curso
     * en marcha no tiene horario importado todavía, los del último curso que sí lo tenga.
     *
     * Es el caso del 1 de septiembre: el curso nuevo arranca sin marco horario (el de Peñalara llega
     * semanas después) y antes esta pantalla ofrecía «1ª a 6ª hora» con los índices 0 a 5 seguidos. En este
     * centro el día tiene OCHO índices de los que dos son recreos (3 y 6), así que aquel sexto índice no
     * era la sexta clase: toda reserva tomada antes del import salía corrida una hora en cuanto el marco
     * real aparecía. Lo que se comprueba es justo eso — que se ofrecen 0,1,2,4,5,7 y no 0..5.
     */
    public function testThePeriodsOfferedAreTheCentresRealOnesBorrowedFromTheLastCourseWithATimetable(): void
    {
        $teacher = $this->user('profe@centro.test');
        $this->material('Radio');

        // Los dos cursos se DERIVAN del día que se va a reservar, nunca escritos a mano: con etiquetas
        // fijas, el día en que el reloj llegase al curso del marco este caso dejaría de probar el respaldo
        // —serían las horas propias— y fallaría por una razón ajena a lo que prueba.
        $current = SchoolYear::current(new \DateTimeImmutable(self::futureDay()));
        $previous = SchoolYear::previous($current);

        // El curso pasado, con el marco horario real del centro: seis clases y dos recreos entre ellas.
        $lastYear = $this->academicYear($previous);
        $this->em->persist($lastYear);
        foreach ([
            [0, '08:25', '09:20', TimeSlotKind::LECTIVE],
            [1, '09:20', '10:15', TimeSlotKind::LECTIVE],
            [2, '10:15', '11:10', TimeSlotKind::LECTIVE],
            [3, '11:10', '11:35', TimeSlotKind::BREAK_TIME],
            [4, '11:35', '12:30', TimeSlotKind::LECTIVE],
            [5, '12:30', '13:25', TimeSlotKind::LECTIVE],
            [6, '13:25', '13:35', TimeSlotKind::BREAK_TIME],
            [7, '13:35', '14:30', TimeSlotKind::LECTIVE],
        ] as [$index, $from, $to, $kind]) {
            $this->em->persist((new TimeSlot())
                ->setAcademicYear($lastYear)
                ->setSlotIndex($index)
                ->setStartsAt(new \DateTimeImmutable($from))
                ->setEndsAt(new \DateTimeImmutable($to))
                ->setKind($kind));
        }

        // Y el curso en marcha dado de alta pero SIN marco: el estado real del servidor el 1 de septiembre.
        $this->em->persist($this->academicYear($current));
        $this->em->flush();

        $this->client->loginUser($teacher);
        $crawler = $this->client->request('GET', '/reservas?fecha='.self::futureDay());

        self::assertResponseIsSuccessful();
        self::assertSame(['0', '1', '2', '4', '5', '7'], $this->offeredSlots($crawler), 'los seis tramos lectivos, con los recreos fuera');

        // Con su hora de reloj, que es lo que identifica el tramo cuando el índice no es su ordinal.
        self::assertStringContainsString('13:35', $crawler->filter('.bgrid thead')->html());
        // Y se dice de dónde salen las horas, para que nadie las lea como las de este curso.
        self::assertSelectorTextContains('body', 'Horas del curso '.$previous);
    }

    /**
     * Sin marco horario en NINGÚN curso —una base sin un solo import— la pantalla sigue sirviendo con seis
     * horas genéricas, y lo dice. Es el único caso en el que no hay numeración del centro que respetar.
     */
    public function testWithNoTimetableAnywhereTheGenericHoursAreOfferedAndSaidToBeGeneric(): void
    {
        $teacher = $this->user('profe@centro.test');
        $this->material('Radio');
        $this->em->flush();

        $this->client->loginUser($teacher);
        $crawler = $this->client->request('GET', '/reservas?fecha='.self::futureDay());

        self::assertSame(['0', '1', '2', '3', '4', '5'], $this->offeredSlots($crawler));
        self::assertSelectorTextContains('body', 'estas seis horas son genéricas');
    }

    /** Varias horas de una vez: una reserva por hora, con el mismo motivo. */
    public function testSeveralHoursAreBookedAtOnce(): void
    {
        $teacher = $this->user('varias@centro.test');
        $cart = $this->material('Carro de portátiles');
        $this->em->flush();

        $this->client->loginUser($teacher);
        $this->bookCells(['material:'.$cart->getId().':'.self::futureDay().':1', 'material:'.$cart->getId().':'.self::futureDay().':2'], 'Proyecto de 4ºA');

        self::assertResponseRedirects();
        $this->em->clear();
        $slots = array_map(static fn (Booking $b): int => $b->getSlotIndex(), $this->em->getRepository(Booking::class)->findBy(['purpose' => 'Proyecto de 4ºA']));
        sort($slots);
        self::assertSame([1, 2], $slots);
    }

    /** Si una de las horas ya está cogida no se reserva NINGUNA: media reserva engaña a quien la hace. */
    public function testSeveralHoursAreAllOrNothing(): void
    {
        $first = $this->user('primero@centro.test');
        $second = $this->user('segundo@centro.test');
        $cart = $this->material('Carro de portátiles');
        $this->em->flush();
        $key = 'material:'.$cart->getId();

        // La segunda persona carga la pantalla con las dos horas libres…
        $this->client->loginUser($second);
        $token = $this->tokenFromScreen();

        // …y entre medias la primera se lleva la 2ª.
        $this->client->loginUser($first);
        $this->book($key, self::futureDay(), 2, 'Solo la segunda');

        $this->client->loginUser($second);
        $this->bookCells([$key.':'.self::futureDay().':1', $key.':'.self::futureDay().':2'], 'Dos horas', $token);
        self::assertResponseRedirects();
        $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'No se ha reservado nada');

        $this->em->clear();
        self::assertCount(0, $this->em->getRepository(Booking::class)->findBy(['purpose' => 'Dos horas']), 'tampoco la hora que estaba libre');
    }

    /** Lo ya cogido no se puede marcar y lo libre sí: la rejilla pinta cada celda con su estado. */
    public function testATakenCellCannotBeTickedButAFreeOneCan(): void
    {
        $teacher = $this->user('filtra@centro.test');
        $radio = $this->material('Radio');
        $camera = $this->material('Cámara');
        $this->em->flush();

        $this->client->loginUser($teacher);
        $this->book('material:'.$radio->getId(), self::futureDay(), 2);
        $crawler = $this->client->request('GET', '/reservas?fecha='.self::futureDay());

        self::assertCount(0, $crawler->filter('input[value="material:'.$radio->getId().':'.self::futureDay().':2"]'), 'la radio está cogida a 2ª');
        self::assertCount(1, $crawler->filter('input[value="material:'.$radio->getId().':'.self::futureDay().':1"]'), 'y libre a 1ª');
        self::assertCount(1, $crawler->filter('input[value="material:'.$camera->getId().':'.self::futureDay().':2"]'));
    }

    /** Horas de dos cosas distintas, o de dos días, no son una reserva: se rechaza entera. */
    public function testCellsOfDifferentThingsOrDaysAreRefused(): void
    {
        $teacher = $this->user('mezcla@centro.test');
        $radio = $this->material('Radio');
        $camera = $this->material('Cámara');
        $this->em->flush();

        $this->client->loginUser($teacher);
        $this->bookCells(['material:'.$radio->getId().':'.self::futureDay().':1', 'material:'.$camera->getId().':'.self::futureDay().':2'], 'Mezcla de cosas');
        $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'una sola cosa y de un solo día');

        $nextDay = (new \DateTimeImmutable(self::futureDay()))->modify('+1 day')->format('Y-m-d');
        $this->bookCells(['material:'.$radio->getId().':'.self::futureDay().':1', 'material:'.$radio->getId().':'.$nextDay.':1'], 'Mezcla de días');

        $this->em->clear();
        self::assertCount(0, $this->em->getRepository(Booking::class)->findAll());
    }

    /** Celdas con basura o un escalar en vez de lista son un POST a mano: aviso y nada guardado, no un error. */
    public function testMalformedCellsAreRefusedWithoutSavingAnything(): void
    {
        $teacher = $this->user('basura@centro.test');
        $radio = $this->material('Radio');
        $this->em->flush();
        $key = 'material:'.$radio->getId().':'.self::futureDay();

        $this->client->loginUser($teacher);
        $token = $this->tokenFromScreen();
        foreach ([[$key.':x'], [$key.':99'], ['basura'], 'solo-texto'] as $cells) {
            $this->client->request('POST', '/reservas/nueva', ['_token' => $token, 'celdas' => $cells, 'motivo' => 'Basura']);
            self::assertResponseRedirects();
        }

        $this->em->clear();
        self::assertCount(0, $this->em->getRepository(Booking::class)->findAll());
    }

    /** Un sábado no se reserva: ni enlazando la fecha a mano ni con un POST. */
    public function testASaturdayCannotBeBooked(): void
    {
        $teacher = $this->user('sabado@centro.test');
        $radio = $this->material('Radio');
        $this->em->flush();
        $saturday = (new \DateTimeImmutable('saturday next week'))->modify('+3 weeks')->format('Y-m-d');
        self::assertSame('6', (new \DateTimeImmutable($saturday))->format('N'));

        $this->client->loginUser($teacher);
        $crawler = $this->client->request('GET', '/reservas?fecha='.$saturday);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('input[name="celdas[]"]'), 'no hay casillas que marcar');

        $this->bookCells(['material:'.$radio->getId().':'.$saturday.':0'], 'Sábado');
        self::assertResponseRedirects();

        $this->em->clear();
        self::assertCount(0, $this->em->getRepository(Booking::class)->findAll());
    }

    /** Una hora que no existe junto a otra válida rechaza el envío entero: no se reserva «lo que cuadra». */
    public function testACellWithAnUnknownHourSavesNothingNotEvenTheValidOne(): void
    {
        $teacher = $this->user('parcial@centro.test');
        $radio = $this->material('Radio');
        $this->em->flush();
        $key = 'material:'.$radio->getId().':'.self::futureDay();

        $this->client->loginUser($teacher);
        $this->client->request('POST', '/reservas/nueva', ['_token' => $this->tokenFromScreen(), 'celdas' => [$key.':0', $key.':99'], 'motivo' => 'Parcial']);
        self::assertResponseRedirects();

        $this->em->clear();
        self::assertCount(0, $this->em->getRepository(Booking::class)->findAll());
    }

    /** Quien reserva un carro ve cuántos equipos lleva; lo que no es un juego de equipos no dice nada. */
    public function testATrolleySaysHowManyDevicesItCarries(): void
    {
        $teacher = $this->user('carro@centro.test');
        $trolley = $this->material('Dora Maar')->setDeviceCount(24);
        $radio = $this->material('Radio');
        $this->em->flush();

        $this->client->loginUser($teacher);
        $crawler = $this->client->request('GET', '/reservas?fecha='.self::futureDay());

        $name = static fn (Material $m): string => trim((string) preg_replace('/\s+/', ' ', $crawler->filter('.bgrid tbody th:contains("'.$m->getName().'")')->text()));
        self::assertSame('Dora Maar Conserjería · 24 equipos', $name($trolley));
        self::assertSame('Radio Conserjería', $name($radio));
    }

    /**
     * La semana: una fila por cosa y un cuadro por día y hora. Lo tuyo sale con su estado, lo libre se
     * marca y lo ocupado cuenta qué es.
     */
    public function testTheWeekShowsEachThingWithItsStatePerHour(): void
    {
        $teacher = $this->user('semana@centro.test');
        $radio = $this->material('Radio');
        $camera = $this->material('Cámara');
        $year = $this->academicYear(SchoolYear::current(new \DateTimeImmutable(self::futureDay())));
        $this->em->persist($year);
        $this->em->persist((new TimeSlot())->setAcademicYear($year)->setSlotIndex(0)->setStartsAt(new \DateTimeImmutable('08:25'))->setEndsAt(new \DateTimeImmutable('09:20'))->setKind(TimeSlotKind::LECTIVE));
        $this->em->flush();
        // Un día laborable dentro de la semana que se mira, para que la reserva caiga en la tabla.
        $day = new \DateTimeImmutable(self::futureDay());
        $monday = $day->modify('-'.((int) $day->format('N') - 1).' days');
        $weekday = $monday->modify('+2 days')->format('Y-m-d');

        $this->client->loginUser($teacher);
        $this->book('material:'.$radio->getId(), $weekday, 0);

        $crawler = $this->client->request('GET', '/reservas/semana?fecha='.$weekday);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('table.bweek .wcell--mine'), 'lo reservado se ve como tuyo');
        self::assertStringContainsString('Reservado por ti', (string) $crawler->filter('table.bweek .wcell--mine')->attr('data-what'));
        self::assertCount(1, $crawler->filter('input[value="material:'.$camera->getId().':'.$weekday.':0"]'), 'lo libre se marca ahí mismo');
        self::assertCount(0, $crawler->filter('input[value="material:'.$radio->getId().':'.$weekday.':0"]'));

        // Un tipo que no existe en el catálogo (aquí no hay carros) no deja la pantalla vacía: vuelve a «Todo».
        $crawler = $this->client->request('GET', '/reservas/semana?fecha='.$weekday.'&tipo=carros');
        self::assertCount(1, $crawler->filter('table.bweek .wcell--mine'));

        $crawler = $this->client->request('GET', '/reservas/semana?fecha='.$weekday.'&tipo=material');
        self::assertCount(2, $crawler->filter('table.bweek tbody tr'));
    }

    /**
     * A course with the term dates the entity requires; only its label and its frame matter here. The
     * terms run back to back, from September to August: the day under test is today plus thirty, and a
     * break between terms would turn it into a non-teaching day whenever the suite runs a month before
     * Christmas or Easter.
     *
     * @param string $schoolYear the course label, e.g. "2025-2026"
     */
    private function academicYear(string $schoolYear): AcademicYear
    {
        $start = (int) substr($schoolYear, 0, 4);

        return (new AcademicYear())
            ->setSchoolYear($schoolYear)
            ->setTerm1Start(new \DateTimeImmutable($start.'-09-01'))
            ->setTerm1End(new \DateTimeImmutable($start.'-12-31'))
            ->setTerm2Start(new \DateTimeImmutable(($start + 1).'-01-01'))
            ->setTerm2End(new \DateTimeImmutable(($start + 1).'-03-31'))
            ->setTerm3Start(new \DateTimeImmutable(($start + 1).'-04-01'))
            ->setTerm3End(new \DateTimeImmutable(($start + 1).'-08-31'));
    }

    public function testOnlyTheOwnerCancelsTheirBooking(): void
    {
        $owner = $this->user('duena@centro.test');
        $other = $this->user('otra@centro.test');
        $radio = $this->material('Radio');
        $this->em->flush();

        $booking = Booking::forMaterial($owner, $radio, new \DateTimeImmutable(self::futureDay()), 2, 'Podcast');
        $this->em->persist($booking);
        $this->em->flush();
        $id = (int) $booking->getId();

        // Una persona ajena no ve el botón y, si lo intenta a pelo, tampoco.
        $this->client->loginUser($other);
        $this->client->request('GET', '/reservas?fecha='.self::futureDay());
        self::assertSelectorNotExists('form[action$="/anular"]');
        $this->client->request('POST', '/reservas/'.$id.'/anular', ['_token' => 'malo']);
        self::assertResponseStatusCodeSame(403);

        $this->em->clear();
        self::assertNotNull($this->em->getRepository(Booking::class)->find($id));
    }

    /**
     * Un día pasado es historia: quien reservó ya no ve Anular y el POST a mano da 403 con el motivo
     * verdadero; un admin sí la ve y la anula.
     */
    public function testOnlyAnAdminCancelsABookingOfAPastDay(): void
    {
        $owner = $this->user('duena@centro.test');
        $adminRole = (new Role())->setCode('direction')->setName('Dirección')->setAdmin(true);
        $this->em->persist($adminRole);
        $admin = $this->user('director@centro.test')->addAssignedRole($adminRole);
        $radio = $this->material('Radio');
        $this->em->flush();
        $yesterday = (new \DateTimeImmutable('yesterday'))->format('Y-m-d');
        $booking = Booking::forMaterial($owner, $radio, new \DateTimeImmutable($yesterday), 2, 'Podcast');
        $this->em->persist($booking);
        $this->em->flush();
        $id = (int) $booking->getId();

        $this->client->loginUser($owner);
        $this->client->request('GET', '/reservas?fecha='.$yesterday);
        self::assertSelectorNotExists('form[action$="/anular"]', 'lo pasado no se anula desde la rejilla');
        $this->client->request('POST', '/reservas/'.$id.'/anular', ['_token' => 'malo']);
        self::assertResponseStatusCodeSame(403);

        $this->client->loginUser($admin);
        $crawler = $this->client->request('GET', '/reservas?fecha='.$yesterday);
        $token = (string) $crawler->filter('form[action$="/anular"] input[name="_token"]')->attr('value');
        $this->client->request('POST', '/reservas/'.$id.'/anular', ['_token' => $token]);
        self::assertResponseRedirects();

        $this->em->clear();
        self::assertNull($this->em->getRepository(Booking::class)->find($id));
    }

    /**
     * «Mías» solo sale si hay una reserva suya en los días a la vista (pasadas incluidas) y deja solo esas
     * filas; sin ninguna, el filtro pedido a mano cae a «Todo».
     */
    public function testTheMineChipFollowsTheDaysOnScreen(): void
    {
        $owner = $this->user('duena@centro.test');
        $radio = $this->material('Radio');
        $this->material('Cámara');
        $this->em->flush();
        $day = self::futureDay();
        $this->em->persist(Booking::forMaterial($owner, $radio, new \DateTimeImmutable($day), 2, 'Podcast'));
        $this->em->flush();

        $this->client->loginUser($owner);
        $this->client->request('GET', '/reservas?fecha='.$day.'&tipo=mias');
        self::assertSelectorExists('.booking-chips a.is-active:contains("Mías")');
        self::assertSelectorTextContains('body', 'Radio');
        self::assertSelectorTextNotContains('table.bgrid', 'Cámara');

        $other = (new \DateTimeImmutable($day))->modify('+1 day')->format('Y-m-d');
        $this->client->request('GET', '/reservas?fecha='.$other.'&tipo=mias');
        self::assertSelectorNotExists('.booking-chips a:contains("Mías")', 'sin reservas ese día no hay chip');
        self::assertSelectorExists('.booking-chips a.is-active:contains("Todo")');
    }

    /** Quien reservó puede mover su reserva a otra hora: la misma fila cambia, no se crea otra. */
    public function testTheOwnerMovesTheirBookingToAnotherHour(): void
    {
        $owner = $this->user('duena@centro.test');
        $radio = $this->material('Radio');
        $this->em->flush();
        $booking = Booking::forMaterial($owner, $radio, new \DateTimeImmutable(self::futureDay()), 2, 'Podcast');
        $this->em->persist($booking);
        $this->em->flush();
        $id = (int) $booking->getId();

        $this->client->loginUser($owner);
        $crawler = $this->client->request('GET', '/reservas/'.$id.'/editar');
        self::assertResponseIsSuccessful();
        $token = (string) $crawler->filter('form[action$="/editar"] input[name="_token"]')->attr('value');
        $this->client->request('POST', '/reservas/'.$id.'/editar', ['_token' => $token, 'fecha' => self::futureDay(), 'tramo' => '4', 'motivo' => 'Podcast de 4º']);
        self::assertResponseRedirects();

        $this->em->clear();
        $all = $this->em->getRepository(Booking::class)->findAll();
        self::assertCount(1, $all);
        self::assertSame(4, $all[0]->getSlotIndex());
        self::assertSame('Podcast de 4º', $all[0]->getPurpose());
    }

    /** Mover a una hora ya cogida se rechaza y la reserva se queda donde estaba. */
    public function testMovingOntoATakenHourIsRefusedAndKeepsTheBooking(): void
    {
        $owner = $this->user('duena@centro.test');
        $other = $this->user('otra@centro.test');
        $radio = $this->material('Radio');
        $this->em->flush();
        $mine = Booking::forMaterial($owner, $radio, new \DateTimeImmutable(self::futureDay()), 2, 'Podcast');
        $theirs = Booking::forMaterial($other, $radio, new \DateTimeImmutable(self::futureDay()), 3, 'Otra cosa');
        $this->em->persist($mine);
        $this->em->persist($theirs);
        $this->em->flush();
        $id = (int) $mine->getId();

        $this->client->loginUser($owner);
        $crawler = $this->client->request('GET', '/reservas/'.$id.'/editar');
        $token = (string) $crawler->filter('form[action$="/editar"] input[name="_token"]')->attr('value');
        $this->client->request('POST', '/reservas/'.$id.'/editar', ['_token' => $token, 'fecha' => self::futureDay(), 'tramo' => '3', 'motivo' => 'Podcast']);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.flash.error', 'otra persona');

        $this->em->clear();
        self::assertSame(2, $this->em->getRepository(Booking::class)->find($id)->getSlotIndex());
    }

    /** Dejar la reserva donde está (solo cambiando el motivo) es válido: no choca consigo misma. */
    public function testEditingOnlyThePurposeDoesNotClashWithItself(): void
    {
        $owner = $this->user('duena@centro.test');
        $radio = $this->material('Radio');
        $this->em->flush();
        $booking = Booking::forMaterial($owner, $radio, new \DateTimeImmutable(self::futureDay()), 2, 'Podcast');
        $this->em->persist($booking);
        $this->em->flush();
        $id = (int) $booking->getId();

        $this->client->loginUser($owner);
        $crawler = $this->client->request('GET', '/reservas/'.$id.'/editar');
        $token = (string) $crawler->filter('form[action$="/editar"] input[name="_token"]')->attr('value');
        $this->client->request('POST', '/reservas/'.$id.'/editar', ['_token' => $token, 'fecha' => self::futureDay(), 'tramo' => '2', 'motivo' => 'Grabación']);

        $this->em->clear();
        self::assertSame('Grabación', $this->em->getRepository(Booking::class)->find($id)->getPurpose());
    }

    /** Corregir otra cosa no borra los grupos de la reserva, ni siquiera los que el horario ya no enseña. */
    public function testEditingKeepsTheGroupsEvenWhenTheTimetableNoLongerHasThem(): void
    {
        $owner = $this->user('duena@centro.test');
        $radio = $this->material('Radio');
        $this->em->flush();
        $booking = Booking::forMaterial($owner, $radio, new \DateTimeImmutable(self::futureDay()), 2, 'Podcast')->setGroupNames(['E9Z']);
        $this->em->persist($booking);
        $this->em->flush();
        $id = (int) $booking->getId();

        $this->client->loginUser($owner);
        $crawler = $this->client->request('GET', '/reservas/'.$id.'/editar');
        self::assertCount(1, $crawler->filter('select[name="grupos[]"] option[value="E9Z"][selected]'));
        $token = (string) $crawler->filter('form[action$="/editar"] input[name="_token"]')->attr('value');
        $this->client->request('POST', '/reservas/'.$id.'/editar', ['_token' => $token, 'fecha' => self::futureDay(), 'tramo' => '2', 'motivo' => 'Otro motivo', 'grupos' => ['E9Z']]);
        self::assertResponseRedirects();

        $this->em->clear();
        self::assertSame('E9Z', $this->em->getRepository(Booking::class)->find($id)->getGroupName());
    }

    /** Se puede mover a otro día, y un token falso no mueve nada. */
    public function testItMovesToAnotherDayAndABadTokenMovesNothing(): void
    {
        $owner = $this->user('duena@centro.test');
        $radio = $this->material('Radio');
        $this->em->flush();
        $booking = Booking::forMaterial($owner, $radio, new \DateTimeImmutable(self::futureDay()), 2, 'Podcast');
        $this->em->persist($booking);
        $this->em->flush();
        $id = (int) $booking->getId();
        $next = (new \DateTimeImmutable(self::futureDay()))->modify('next weekday')->format('Y-m-d');

        $this->client->loginUser($owner);
        $this->client->request('POST', '/reservas/'.$id.'/editar', ['_token' => 'malo', 'fecha' => $next, 'tramo' => '2', 'motivo' => 'Podcast']);
        self::assertResponseStatusCodeSame(403);

        $crawler = $this->client->request('GET', '/reservas/'.$id.'/editar');
        $token = (string) $crawler->filter('form[action$="/editar"] input[name="_token"]')->attr('value');
        $this->client->request('POST', '/reservas/'.$id.'/editar', ['_token' => $token, 'fecha' => $next, 'tramo' => '2', 'motivo' => 'Podcast']);

        $this->em->clear();
        self::assertSame($next, $this->em->getRepository(Booking::class)->find($id)->getDate()->format('Y-m-d'));
    }

    /** Solo quien la hizo edita su reserva: otra persona recibe un 403. */
    public function testOnlyTheOwnerEditsTheirBooking(): void
    {
        $owner = $this->user('duena@centro.test');
        $other = $this->user('otra@centro.test');
        $radio = $this->material('Radio');
        $this->em->flush();
        $booking = Booking::forMaterial($owner, $radio, new \DateTimeImmutable(self::futureDay()), 2, 'Podcast');
        $this->em->persist($booking);
        $this->em->flush();

        $this->client->loginUser($other);
        $this->client->request('GET', '/reservas/'.$booking->getId().'/editar');
        self::assertResponseStatusCodeSame(403);
    }

    /** Lo que ya ocurrió no se corrige. */
    public function testAPastBookingCannotBeEdited(): void
    {
        $owner = $this->user('duena@centro.test');
        $radio = $this->material('Radio');
        $this->em->flush();
        $booking = Booking::forMaterial($owner, $radio, new \DateTimeImmutable('-3 days'), 2, 'Podcast');
        $this->em->persist($booking);
        $this->em->flush();

        $this->client->loginUser($owner);
        $this->client->request('GET', '/reservas/'.$booking->getId().'/editar');
        self::assertResponseRedirects();
        $this->client->followRedirect();
        self::assertSelectorTextContains('.flash.error', 'ya ha pasado');
    }

    /** La celda «Tuyo» de la rejilla lleva Editar y Anular: no hay que ir a buscar la lista de abajo. */
    public function testYourOwnCellOffersEditAndCancelInTheGrid(): void
    {
        $owner = $this->user('duena@centro.test');
        $radio = $this->material('Radio');
        $this->em->flush();
        $booking = Booking::forMaterial($owner, $radio, new \DateTimeImmutable(self::futureDay()), 2, 'Podcast');
        $this->em->persist($booking);
        $this->em->flush();

        $this->client->loginUser($owner);
        $crawler = $this->client->request('GET', '/reservas?fecha='.self::futureDay());
        self::assertCount(1, $crawler->filter('.bgrid a[href$="/'.$booking->getId().'/editar"]'));
        self::assertCount(1, $crawler->filter('.bgrid form[action$="/'.$booking->getId().'/anular"]'));
    }

    /**
     * El curso del día de las pruebas con una clase por grupo: de ahí sale la lista del desplegable de
     * grupos. Los nombres, tal cual los trae Peñalara (con el espacio de «E2 AA»).
     *
     * @param list<string> $groups the group names the timetable teaches
     */
    private function courseTeaching(array $groups): void
    {
        $year = $this->academicYear(SchoolYear::current(new \DateTimeImmutable(self::futureDay())));
        $this->em->persist($year);
        $teacher = $this->user('horario@centro.test');
        foreach ($groups as $group) {
            $this->em->persist((new ScheduleEntry())
                ->setAcademicYear($year)->setTeacher($teacher)
                ->setWeekday(Weekday::MONDAY)->setSlotIndex(0)
                ->setStartsAt(new \DateTimeImmutable('08:25'))->setEndsAt(new \DateTimeImmutable('09:20'))
                ->setKind(ScheduleActivityKind::LECTIVE)
                ->setGroupName($group)->setSubjectName('Lengua'));
        }
    }

    /**
     * Posts the booking form with the token the screen hands out for that day and period.
     *
     * @param array<string, mixed> $fields the fields besides the token, day and period
     */
    private function postBooking(int $slot, array $fields): void
    {
        $crawler = $this->client->request('GET', '/reservas?fecha='.self::futureDay().'&tramos[]='.$slot);
        $token = (string) $crawler->filter('form[action="/reservas/nueva"] input[name="_token"]')->attr('value');
        $this->client->request('POST', '/reservas/nueva', ['_token' => $token, 'fecha' => self::futureDay(), 'tramos' => [(string) $slot]] + $fields);
    }

    /** Los grupos se eligen de los del horario, varios a la vez, y se guardan juntos en la reserva. */
    public function testSeveralGroupsFromTheTimetableAreStoredTogether(): void
    {
        $teacher = $this->user('grupos@centro.test');
        $radio = $this->material('Radio');
        $this->courseTeaching(['B1A', 'E2 AA', 'E1C']);
        $this->em->flush();

        $this->client->loginUser($teacher);
        $crawler = $this->client->request('GET', '/reservas?fecha='.self::futureDay().'&tramos[]=2');
        $offered = $crawler->filter('select#grupos option')->each(static fn ($o): string => (string) $o->attr('value'));
        self::assertSame(['B1A', 'E1C', 'E2 AA'], $offered);

        $this->postBooking(2, ['recurso' => 'material:'.$radio->getId(), 'motivo' => 'Dos grupos', 'grupos' => ['B1A', 'E2 AA']]);

        self::assertResponseRedirects();
        $this->em->clear();
        $stored = $this->em->getRepository(Booking::class)->findOneBy(['purpose' => 'Dos grupos']);
        self::assertNotNull($stored);
        self::assertSame('B1A, E2 AA', $stored->getGroupName());
    }

    /** Un grupo que no está en el horario solo llega con un POST a mano: no se guarda nada. */
    public function testAGroupThatIsNotInTheTimetableIsRefused(): void
    {
        $teacher = $this->user('inventa@centro.test');
        $radio = $this->material('Radio');
        $this->courseTeaching(['B1A']);
        $this->em->flush();

        $this->client->loginUser($teacher);
        $this->postBooking(2, ['recurso' => 'material:'.$radio->getId(), 'motivo' => 'Grupo falso', 'grupos' => ['B1A', 'INVENTADO']]);

        self::assertResponseRedirects();
        $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'no está en el horario');
        $this->em->clear();
        self::assertNull($this->em->getRepository(Booking::class)->findOneBy(['purpose' => 'Grupo falso']));
    }

    /** Sin grupos no pasa nada: el campo es opcional y la reserva se guarda sin grupo, no con uno vacío. */
    public function testABookingWithoutGroupsHasNone(): void
    {
        $teacher = $this->user('singrupo@centro.test');
        $radio = $this->material('Radio');
        $this->courseTeaching(['B1A']);
        $this->em->flush();

        $this->client->loginUser($teacher);
        $this->postBooking(2, ['recurso' => 'material:'.$radio->getId(), 'motivo' => 'Sin grupo']);

        self::assertResponseRedirects();
        $this->em->clear();
        $stored = $this->em->getRepository(Booking::class)->findOneBy(['purpose' => 'Sin grupo']);
        self::assertNotNull($stored);
        self::assertNull($stored->getGroupName());
    }

    /** «Tus reservas» va ANTES de la rejilla y lista todo lo tuyo por venir, también lo de hoy; la rejilla lo marca como tuyo. */
    public function testYourUpcomingBookingsAreListedAboveTheGridAndMarkedInIt(): void
    {
        $teacher = $this->user('mias@centro.test');
        $radio = $this->material('Radio');
        $this->em->flush();
        $this->em->persist(Booking::forMaterial($teacher, $radio, new \DateTimeImmutable(self::futureDay()), 2, 'El mismo día'));
        $this->em->persist(Booking::forMaterial($teacher, $radio, (new \DateTimeImmutable(self::futureDay()))->modify('+1 day'), 2, 'Al día siguiente'));
        $this->em->flush();

        $this->client->loginUser($teacher);
        $crawler = $this->client->request('GET', '/reservas?fecha='.self::futureDay());

        self::assertCount(1, $crawler->filter('.bcell--mine'));
        $mine = $crawler->filter('.booking-mine')->text();
        self::assertStringContainsString('Al día siguiente', $mine);
        self::assertStringContainsString('El mismo día', $mine);
        self::assertCount(0, $crawler->filter('.booking-grid ~ .booking-mine'), 'no debe quedar debajo de la rejilla');
    }

    /** Sin reservas por venir no sale el cuadro: un «no tienes ninguna» arriba del todo sería ruido. */
    public function testWithNoUpcomingBookingsThereIsNoYourBookingsBox(): void
    {
        $this->client->loginUser($this->user('sinreservas@centro.test'));
        $crawler = $this->client->request('GET', '/reservas?fecha='.self::futureDay());

        self::assertCount(0, $crawler->filter('.booking-mine'));
    }

    /** Los chips de tipo separan carros, aulas de informática, otro material y otros espacios, y solo quitan filas. */
    public function testTypeChipsSplitTheCatalogueAndOnlyRemoveRows(): void
    {
        $teacher = $this->user('chips@centro.test');
        $this->material('Carro Uno')->setDeviceCount(20);
        $this->material('Radio');
        $this->room('INF1', RoomKind::COMPUTER_ROOM, reservable: true);
        $this->room('AULA 1', RoomKind::CLASSROOM, reservable: true);
        $this->em->flush();

        $this->client->loginUser($teacher);
        $crawler = $this->client->request('GET', '/reservas?fecha='.self::futureDay());
        self::assertCount(4, $crawler->filter('.bgrid tbody tr'));
        self::assertSame(['Todo 4', 'Carros de portátiles 1', 'Aulas de informática 1', 'Otro material 1', 'Otros espacios 1'], $crawler->filter('.booking-chips a')->each(static fn ($a): string => trim((string) preg_replace('/\s+/', ' ', $a->text()))));

        $crawler = $this->client->request('GET', '/reservas?fecha='.self::futureDay().'&tipo=carros');
        self::assertCount(1, $crawler->filter('.bgrid tbody tr'));
        self::assertSelectorTextContains('.bgrid tbody', 'Carro Uno');
    }
}
