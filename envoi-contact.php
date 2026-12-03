<?php
header('Content-Type: application/json');

function repondre($code, $message) {
    http_response_code($code);
    echo json_encode(["ok" => false, "erreur" => $message]);
    exit;
}

function repondreSucces() {
    echo json_encode(["ok" => true]);
    exit;
}

function compterCaracteres($texte) {
    $nombre = preg_match_all('/./us', $texte);
    return $nombre === false ? -1 : $nombre;
}

// On accepte uniquement les requêtes POST
if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    header('Allow: POST');
    repondre(405, "Méthode non autorisée");
}

// Limite la taille totale avant tout traitement coûteux.
if (isset($_SERVER["CONTENT_LENGTH"]) && (int) $_SERVER["CONTENT_LENGTH"] > 16384) {
    repondre(413, "Message trop volumineux");
}

// Réponse silencieuse au champ piège pour ne pas révéler la détection aux robots.
if (!empty($_POST["website"])) {
    repondreSucces();
}

// Récupération et nettoyage des champs
$nomInput      = $_POST["nom"] ?? null;
$courrielInput = $_POST["courriel"] ?? null;
$sujetInput    = $_POST["sujet"] ?? "";
$messageInput  = $_POST["message"] ?? null;

if (!is_string($nomInput) || !is_string($courrielInput) || !is_string($sujetInput) || !is_string($messageInput)) {
    repondre(400, "Champs invalides");
}

$nom      = trim(strip_tags($nomInput));
$courriel = trim($courrielInput);
$sujet    = trim(strip_tags($sujetInput));
$message  = trim($messageInput);
$longueurNom = compterCaracteres($nom);
$longueurMessage = compterCaracteres($message);

// Limites de caractères pour les champs texte; limite de courriel exprimée en octets.
if (
    $nom === "" ||
    $longueurNom < 0 ||
    $longueurNom > 100 ||
    strlen($courriel) > 254 ||
    strlen($sujet) > 40 ||
    $message === "" ||
    $longueurMessage < 0 ||
    $longueurMessage > 5000 ||
    preg_match('/[\r\n]/', $sujet) ||
    !filter_var($courriel, FILTER_VALIDATE_EMAIL)
) {
    repondre(400, "Champs manquants ou invalides");
}

// Les sujets sont issus des choix prédéfinis du formulaire, jamais d'un texte libre.
$sujetsAutorises = ["", "commande", "produit", "livraison", "reaction", "autre", "order", "product", "shipping", "other"];
if (!in_array($sujet, $sujetsAutorises, true)) {
    repondre(400, "Sujet invalide");
}
if ($sujet === "") {
    $sujet = "Non précisé";
}

// Limitation à cinq envois par adresse IP sur une fenêtre glissante de 15 minutes.
$adresseIp = $_SERVER["REMOTE_ADDR"] ?? "";
if (!filter_var($adresseIp, FILTER_VALIDATE_IP)) {
    repondre(503, "Service temporairement indisponible");
}

$dossierLimite = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR)
    . DIRECTORY_SEPARATOR . "psorelya-contact-" . hash("sha256", __DIR__);
if (
    (!is_dir($dossierLimite) && !@mkdir($dossierLimite, 0700) && !is_dir($dossierLimite)) ||
    is_link($dossierLimite) ||
    !is_writable($dossierLimite)
) {
    repondre(503, "Service temporairement indisponible");
}
@chmod($dossierLimite, 0700);

$fichierLimite = $dossierLimite . DIRECTORY_SEPARATOR . "envois.json";
if (is_link($fichierLimite)) {
    repondre(503, "Service temporairement indisponible");
}
$fichier = @fopen($fichierLimite, "c+");
if ($fichier === false) {
    repondre(503, "Service temporairement indisponible");
}

$statFichier = fstat($fichier);
if ($statFichier === false || ($statFichier["mode"] & 0170000) !== 0100000 || !flock($fichier, LOCK_EX)) {
    fclose($fichier);
    repondre(503, "Service temporairement indisponible");
}
@chmod($fichierLimite, 0600);

rewind($fichier);
$contenuLimite = stream_get_contents($fichier);
$envois = $contenuLimite === "" ? [] : json_decode($contenuLimite, true);
if (!is_array($envois)) {
    flock($fichier, LOCK_UN);
    fclose($fichier);
    repondre(503, "Service temporairement indisponible");
}

$maintenant = time();
$fenetre = 900;
$cleIp = hash("sha256", $adresseIp);
$horodatages = $envois[$cleIp] ?? [];
if (!is_array($horodatages)) {
    $horodatages = [];
}
$horodatages = array_values(array_filter($horodatages, function ($horodatage) use ($maintenant, $fenetre) {
    return is_int($horodatage) && $horodatage > $maintenant - $fenetre;
}));

if (count($horodatages) >= 5) {
    $attente = max(1, $horodatages[0] + $fenetre - $maintenant);
    flock($fichier, LOCK_UN);
    fclose($fichier);
    header("Retry-After: " . $attente);
    repondre(429, "Trop de messages envoyés. Veuillez réessayer plus tard.");
}

$horodatages[] = $maintenant;
$envois[$cleIp] = $horodatages;
foreach ($envois as $cle => $dates) {
    if (!is_array($dates)) {
        unset($envois[$cle]);
        continue;
    }
    $dates = array_values(array_filter($dates, function ($horodatage) use ($maintenant, $fenetre) {
        return is_int($horodatage) && $horodatage > $maintenant - $fenetre;
    }));
    if ($dates === []) {
        unset($envois[$cle]);
    } else {
        $envois[$cle] = $dates;
    }
}

rewind($fichier);
if (!ftruncate($fichier, 0) || fwrite($fichier, json_encode($envois)) === false || !fflush($fichier)) {
    flock($fichier, LOCK_UN);
    fclose($fichier);
    repondre(503, "Service temporairement indisponible");
}
flock($fichier, LOCK_UN);
fclose($fichier);

// Construction du courriel
$destinataire = "psorelya@gmail.com";
$objet        = "Nouveau message du site Psorelya — " . $sujet;

$corps  = "Vous avez reçu un nouveau message via le formulaire de contact.\n\n";
$corps .= "Nom      : " . $nom . "\n";
$corps .= "Courriel : " . $courriel . "\n";
$corps .= "Sujet    : " . $sujet . "\n";
$corps .= "------------------------------------------\n\n";
$corps .= $message . "\n";

// En-têtes : l'expéditeur est le domaine (pour la délivrabilité),
// le Reply-To est le visiteur (pour répondre directement)
$headers  = "From: Psorelya <info@psorelya.com>\r\n";
$headers .= "Reply-To: " . $courriel . "\r\n";
$headers .= "Content-Type: text/plain; charset=UTF-8\r\n";

// Envoi — le 5e paramètre (-f) fixe l'expéditeur d'enveloppe,
// ce qui améliore la délivrabilité et l'alignement SPF sur cPanel
if (mail($destinataire, $objet, $corps, $headers)) {
    repondreSucces();
} else {
    repondre(500, "Échec de l'envoi");
}
?>
