<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use App\Database;

Flight::set('flight.views.path', __DIR__ . '/../views');

$rendreAccueil = static function (PDO $pdo, ?string $message, string $type, array $saisie, string $dateJour): void {
    Flight::render('accueil', [
        'reservations' => $pdo->query('SELECT * FROM reservations ORDER BY date_debut, id')->fetchAll(),
        'menus' => $pdo->query('SELECT code, libelle, prix FROM menus ORDER BY prix')->fetchAll(),
        'message' => $message,
        'type' => $type,
        'saisie' => $saisie,
        'dateJour' => $dateJour,
    ]);
};

$dateValide = static function (string $date): bool {
    $dateFormatee = DateTime::createFromFormat('!Y-m-d', $date);
    $erreurs = DateTime::getLastErrors();

    return $dateFormatee !== false
        && $dateFormatee->format('Y-m-d') === $date
        && ($erreurs === false || ($erreurs['warning_count'] === 0 && $erreurs['error_count'] === 0));
};

Flight::route('GET /', function () use ($rendreAccueil) {
    $rendreAccueil(Database::connexion(), null, 'succes', [], '2026-03-02');
});


Flight::route('POST /reserver', function () {
    $d = Flight::request()->data;
    $client = trim((string) ($d->client ?? ''));
    $menu = trim((string) ($d->menu ?? ''));
    $couverts = trim((string) ($d->couverts ?? ''));
    $debut = trim((string) ($d->date_debut ?? ''));
    $fin = trim((string) ($d->date_fin ?? ''));
    $jour = trim((string) ($d->date_jour ?? ''));

    $pdo = Database::connexion();
    $menus = $pdo->query('SELECT code, libelle, prix FROM menus ORDER BY prix')->fetchAll();

    $saisie = [
        'client' => $client,
        'menu' => $menu,
        'couverts' => $couverts,
        'date_debut' => $debut,
        'date_fin' => $fin,
    ];

    $erreur = null;

    $parseDate = static function (string $value): ?DateTimeImmutable {
        $dt = DateTimeImmutable::createFromFormat('Y-m-d', $value);
        $errors = DateTimeImmutable::getLastErrors();
        $warningCount = $errors['warning_count'] ?? 0;
        $errorCount = $errors['error_count'] ?? 0;
        if ($dt === false || $warningCount > 0 || $errorCount > 0 || $dt->format('Y-m-d') !== $value) {
            return null;
        }
        return $dt;
    };

    $dateJourObj = $parseDate($jour);
    $dateDebutObj = $parseDate($debut);
    $dateFinObj = $parseDate($fin);
    $couvertsInt = (int) $couverts; // T2 validera le format; T3 utilise la valeur entière.

    // R3 - Délai de préparation : début au moins 2 jours après la date du jour.
    if ($erreur === null && $dateJourObj !== null && $dateDebutObj !== null) {
        $ecart = (int) $dateJourObj->diff($dateDebutObj)->format('%r%a');
        if ($ecart < 2) {
            $erreur = 'Refusé - R3';
        }
    }

    // R4 - Disponibilité : pour chaque jour, couverts confirmés + demandés <= 120.
    // Les réservations annulées ne comptent pas (filtre statut = 'confirmee').
    if ($erreur === null && $dateDebutObj !== null && $dateFinObj !== null) {
        $stmt = $pdo->prepare(
            "SELECT COALESCE(SUM(couverts), 0)
             FROM reservations
             WHERE statut = 'confirmee'
               AND date_debut <= :jour
               AND date_fin >= :jour"
        );

        for ($dJour = $dateDebutObj; $dJour <= $dateFinObj; $dJour = $dJour->modify('+1 day')) {
            $jourStr = $dJour->format('Y-m-d');
            $stmt->execute([':jour' => $jourStr]);
            $dejaReserves = (int) $stmt->fetchColumn();

            if ($dejaReserves + $couvertsInt > 120) {
                $erreur = 'Refusé - R4';
                break;
            }
        }
    }

    if ($erreur !== null) {
        Flight::render('accueil', [
            'reservations' => $pdo->query('SELECT * FROM reservations ORDER BY date_debut, id')->fetchAll(),
            'menus' => $menus,
            'message' => $erreur,
            'type' => 'erreur',
            'saisie' => $saisie,
            'dateJour' => $jour !== '' ? $jour : '2026-03-02',
        ]);
        return;
    }

    try {
        $pdo->prepare(
            "INSERT INTO reservations
                (client, menu, couverts, date_debut, date_fin, montant, statut, date_reservation)
             VALUES (?, ?, ?, ?, ?, 0, ?, ?)"
        )->execute([$client, $menu, $couvertsInt, $debut, $fin, 'confirmee', $jour]);

        Flight::render('accueil', [
            'reservations' => $pdo->query('SELECT * FROM reservations ORDER BY date_debut, id')->fetchAll(),
            'menus' => $menus,
            'message' => 'Reservation enregistree',
            'type' => 'succes',
            'saisie' => [],
            'dateJour' => $jour !== '' ? $jour : '2026-03-02',
        ]);
    } catch (\Throwable $e) {
        Flight::render('accueil', [
            'reservations' => $pdo->query('SELECT * FROM reservations ORDER BY date_debut, id')->fetchAll(),
            'menus' => $menus,
            'message' => 'Erreur lors de la reservation.',
            'type' => 'erreur',
            'saisie' => $saisie,
            'dateJour' => $jour !== '' ? $jour : '2026-03-02',
        ]);
    }
});
Flight::route('POST /reserver', function () use ($rendreAccueil, $dateValide) {
    $pdo = Database::connexion();
    $donnees = Flight::request()->data->getData();
    $client = isset($donnees['client']) && is_string($donnees['client']) ? trim($donnees['client']) : '';
    $menu = isset($donnees['menu']) && is_string($donnees['menu']) ? $donnees['menu'] : '';
    $couverts = isset($donnees['couverts']) && is_string($donnees['couverts']) ? $donnees['couverts'] : '';
    $dateDebut = isset($donnees['date_debut']) && is_string($donnees['date_debut']) ? $donnees['date_debut'] : '';
    $dateFin = isset($donnees['date_fin']) && is_string($donnees['date_fin']) ? $donnees['date_fin'] : '';
    $dateJour = isset($donnees['date_jour']) && is_string($donnees['date_jour']) ? $donnees['date_jour'] : '';
    $saisie = [
        'client' => $client,
        'menu' => $menu,
        'couverts' => $couverts,
        'date_debut' => $dateDebut,
        'date_fin' => $dateFin,
    ];

    $stmt = $pdo->prepare('SELECT code FROM menus WHERE code = :code');
    $stmt->execute([':code' => $menu]);
    $menuExiste = $stmt->fetchColumn() !== false;

    if ($client === '' || preg_match('//u', $client) !== 1 || mb_strlen($client, 'UTF-8') > 40) {
        $rendreAccueil($pdo, 'R1 : le nom du client doit contenir de 1 à 40 caractères.', 'erreur', $saisie, $dateJour);
        return;
    }

    if (preg_match('/\A(?:[1-9]|[1-4][0-9]|50)\z/', $couverts) !== 1) {
        $rendreAccueil($pdo, 'R1 : les couverts doivent être un entier de 1 à 50.', 'erreur', $saisie, $dateJour);
        return;
    }

    if (!$menuExiste) {
        $rendreAccueil($pdo, 'R1 : le menu choisi n’existe pas.', 'erreur', $saisie, $dateJour);
        return;
    }

    if (!$dateValide($dateDebut) || !$dateValide($dateFin) || !$dateValide($dateJour)) {
        $rendreAccueil($pdo, 'R2 : les dates doivent être valides et au format AAAA-MM-JJ.', 'erreur', $saisie, $dateJour);
        return;
    }

    $debut = new DateTimeImmutable($dateDebut);
    $fin = new DateTimeImmutable($dateFin);
    $duree = (int) $debut->diff($fin)->format('%r%a');

    if ($duree < 0 || $duree > 4) {
        $rendreAccueil($pdo, 'R2 : la date de fin doit suivre le début et la réservation ne peut pas dépasser 5 jours.', 'erreur', $saisie, $dateJour);
        return;
    }

    $stmt = $pdo->prepare(
        'INSERT INTO reservations (client, menu, couverts, date_debut, date_fin, montant, statut, date_reservation)
         VALUES (:client, :menu, :couverts, :date_debut, :date_fin, 0, \'confirmee\', :date_reservation)'
    );
    $stmt->execute([
        ':client' => $client,
        ':menu' => $menu,
        ':couverts' => (int) $couverts,
        ':date_debut' => $dateDebut,
        ':date_fin' => $dateFin,
        ':date_reservation' => $dateJour,
    ]);

    $rendreAccueil(
        $pdo,
        'Réservation enregistrée. Montant : 0 Ar.',
        'succes',
        [],
        $dateJour
    );
});

Flight::route('POST /annuler/@id', function (string $id) use ($rendreAccueil, $dateValide) {
    $pdo = Database::connexion();
    $donnees = Flight::request()->data->getData();
    $dateJour = isset($donnees['date_jour']) && is_string($donnees['date_jour']) ? $donnees['date_jour'] : '';

    if (preg_match('/\A[1-9][0-9]*\z/', $id) !== 1 || !$dateValide($dateJour)) {
        $rendreAccueil($pdo, 'R8 : réservation introuvable ou date du jour invalide.', 'erreur', [], $dateJour);
        return;
    }

    $stmt = $pdo->prepare('SELECT * FROM reservations WHERE id = :id');
    $stmt->execute([':id' => $id]);
    $reservation = $stmt->fetch();

    if ($reservation === false || $reservation['statut'] !== 'confirmee') {
        $rendreAccueil($pdo, 'R8 : réservation introuvable ou déjà annulée.', 'erreur', [], $dateJour);
        return;
    }

    $aujourdhui = new DateTimeImmutable($dateJour);
    $premierJour = new DateTimeImmutable($reservation['date_debut']);
    $ecart = (int) $aujourdhui->diff($premierJour)->format('%r%a');

    if ($ecart < 0) {
        $rendreAccueil($pdo, 'R8 : une réservation déjà commencée ne peut pas être annulée.', 'erreur', [], $dateJour);
        return;
    }

    $pourcentage = $ecart >= 7 ? 100 : ($ecart >= 3 ? 50 : 0);
    $remboursement = intdiv((int) $reservation['montant'] * $pourcentage, 100);
    $stmt = $pdo->prepare(
        'UPDATE reservations
         SET statut = \'annulee\', date_annulation = :date_annulation, remboursement = :remboursement
         WHERE id = :id AND statut = \'confirmee\''
    );
    $stmt->execute([
        ':date_annulation' => $dateJour,
        ':remboursement' => $remboursement,
        ':id' => $id,
    ]);

    if ($stmt->rowCount() !== 1) {
        $rendreAccueil($pdo, 'R8 : la réservation a déjà été annulée.', 'erreur', [], $dateJour);
        return;
    }

    $rendreAccueil(
        $pdo,
        'Réservation annulée. Remboursement : ' . number_format($remboursement, 0, '', ' ') . ' Ar.',
        'succes',
        [],
        $dateJour
    );
});

Flight::start();
