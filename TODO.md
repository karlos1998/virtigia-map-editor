# TODO

## Łup z walki uruchamianej dialogiem

Obecnie `guaranteed_loot` i tabela łupu należą do BaseNPC. Dla questa
„Lament Valmora Sare” wystarcza włączenie tej flagi u Uldyna zwanego Wielkim
(Retro, BaseNPC 2519) i przypisanie Posążka Uldyna do jego łupu: jedyna ścieżka
rozpoczęcia walki prowadzi przez właściwą opcję dialogową tego questa.

Jeżeli ten sam BaseNPC otrzyma kolejną opcję rozpoczęcia walki, np. w innym
queście, obecny model przyzna ten sam łup również z tej walki. Wtedy potrzebny
będzie osobny kontekst walki przekazywany przez dialog oraz nagroda zależna od
tego kontekstu i etapu questa. Przedmiot powinien trafiać do łupu dopiero po
zwycięstwie; przegrana, ponowienie walki i walka grupowa wymagają osobnych testów.

Nie rozszerzać teraz mechaniki silnika na potrzeby jednej ścieżki Uldyna.
