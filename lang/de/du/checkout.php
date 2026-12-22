<?php

/*
|--------------------------------------------------------------------------
| Kasse, geduzt
|--------------------------------------------------------------------------
|
| Gilt, wenn `statamic-payments.anrede` auf `du` steht. Nur die Zeilen, die
| sich von `../checkout.php` unterscheiden.
|
*/

return [
    'thanks_expired_body' => 'Die Seite nach dem Kauf ist nur eine Weile erreichbar. Was du gekauft hast, findest du in deinem Kundenkonto. Dort meldest du dich mit der E-Mail-Adresse an, mit der du bestellt hast.',
    'refused_blocked' => 'Diese Bestellung können wir leider nicht annehmen. Bitte schreib uns, wenn du Fragen hast.',
    'refused_rate_limited' => 'Zu viele Bestellversuche in kurzer Zeit. Bitte versuch es in einigen Minuten noch einmal.',
    'refused_captcha' => 'Bitte bestätige, dass du kein Roboter bist, und schick die Bestellung noch einmal ab.',
    'refused_physical_follow_up' => 'Für diesen Artikel ist eine Versandart erforderlich. Bitte starte eine neue Bestellung.',
    'refused_shipping_changed' => 'Der Warenkorb hat sich geändert. Bitte starte eine neue Bestellung, um den Versand neu zu berechnen.',
    'refused_stock' => 'Ein Artikel ist in der gewünschten Menge nicht mehr verfügbar.',
    'refused_already_paid' => 'Deine Bestellung ist schon bezahlt. Die Bestätigung kommt per E-Mail.',
    'refused_still_open' => 'Zu deiner Bestellung läuft noch eine Zahlung. Damit du nicht doppelt zahlst, starten wir keine zweite. Bitte versuch es später noch einmal.',
    'refused_shipping' => 'Bitte wähle eine Versandart.',
    'refused_shipping_address' => 'Bitte gib eine Lieferanschrift an.',
    'refused_country' => 'Dieses Angebot ist in deinem Land leider nicht erhältlich.',
];
