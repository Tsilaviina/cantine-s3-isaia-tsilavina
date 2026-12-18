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

    $aujourdhui = new DateTimeImmutable($dateJour);
    $ecart = (int) $aujourdhui->diff($debut)->format('%r%a');

    if ($ecart < 2) {
        $rendreAccueil($pdo, 'R3 : le premier jour doit être au moins 2 jours après la date du jour.', 'erreur', $saisie, $dateJour);
        return;
    }

    $stmt = $pdo->prepare(
        'SELECT COALESCE(SUM(couverts), 0)
         FROM reservations
         WHERE statut = \'confirmee\' AND date_debut <= :jour AND date_fin >= :jour'
    );
    $jour = $debut;

    for ($i = 0; $i <= $duree; $i++) {
        $stmt->execute([':jour' => $jour->format('Y-m-d')]);
        $couvertsReserves = (int) $stmt->fetchColumn();

        if ($couvertsReserves + (int) $couverts > 120) {
            $rendreAccueil($pdo, 'R4 : il ne reste pas assez de couverts disponibles pour toute la période.', 'erreur', $saisie, $dateJour);
            return;
        }

        $jour = $jour->modify('+1 day');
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
