# 3D-Oberfläche als Standard und selbstständige Bots

## 3D-Oberfläche

- `/` und die Anmeldung führen zu `/play-3d`.
- Wer eine alte Adresse direkt im Browser öffnet (zum Beispiel `/overview`), landet im passenden 3D-Bereich.
  Zuständig ist `app/Http/Middleware/Live3dDefaultInterface.php`.
- Einige Bereiche (Nachrichten, Allianz, Optionen, Händler …) zeigen weiterhin die Originalseite **innerhalb**
  der 3D-Oberfläche. Deshalb bleiben die alten Seiten im Code. Rahmen, AJAX und Formulare werden nicht umgeleitet.
- Zur Fehlersuche lässt sich die alte Oberfläche mit `CLASSIC_INTERFACE=true` in der `.env` wieder einschalten.

## Loginseite

`resources/views/live3d/login.blade.php` zeigt Anmeldung und Registrierung im Stil der 3D-Oberfläche. Der Planet
im Hintergrund ist reine Dekoration und lädt erst nach der Seite. Die alte Loginseite erscheint nur noch mit
`CLASSIC_INTERFACE=true`.

## Bots

`ogamex:bots:tick` läuft jede Minute über den Scheduler und erledigt zwei Dinge:

1. **Ankünfte verbuchen.** Sonden, Angriffe und Rückflüge der Bots werden mit der originalen Missionslogik
   abgeschlossen. Das geschah vorher nur, wenn ein Spieler eine Seite öffnete. Bots tun das nie, daher blieb
   ihre erste Spionagesonde für immer unterwegs und blockierte jeden Überfall.
2. **Entscheidungen treffen.** Ausbau, Forschung, Flottenbau, Spionage und Überfall.

Regeln für Überfälle:

- Ziele sind andere Bots im Umkreis von 20 Systemen. Inaktive und aktive menschliche Spieler haben je eine eigene
  Option im Adminbereich. Administratoren und Spieler im Urlaubsmodus werden nie angegriffen.
- Aktive Anfänger (weniger als 20 % der Punkte des Bots) sind geschützt. Alle Bots zusammen dürfen einen Menschen
  höchstens sechsmal in 24 Stunden überfallen und zwölfmal ausspähen.
- Vor jedem Angriff steht ein eigener, höchstens 30 Minuten alter Spionagebericht.
- Ausgespäht wird nur, wer laut öffentlicher Militärwertung schlagbar ist. Große Flotten schießen sonst alle Sonden ab.
- Die eigene Flotte muss dem Bericht um den Faktor `strength` überlegen sein. Reicht ein kleiner Verband nicht,
  fliegt die ganze Kampfflotte.
- Je Ziel höchstens sechs Angriffe in 24 Stunden und mindestens 30 Minuten Abstand.

Kleine Flotten haben Vorrang. Ist die Flotte im Verhältnis zur Produktion schon groß, wechseln sich Ausbau und
Schiffsbau ab. Bei Energiemangel kommt das nächste Kraftwerk vor weiteren Minen.
