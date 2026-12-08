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

## Przedmioty fabularne i kontekst walki — projekt do przemyślenia

Poniższe punkty są propozycją kierunku, nie zatwierdzonym kontraktem silnika.
Teraz wdrożono tylko możliwość ponownej walki z Uldynem na kroku 1217 questa
165, gdy gracz nie ma Posążka Uldyna (29465). Posiadanie posążka wybiera
bezpieczną gałąź bez walki. Ponowna walka pozostawia krok 1217; przedmiot nadal
pochodzi z łupu, a nie z dialogowej nagrody przed zwycięstwem.

- **Pewne doręczenie przedmiotu questowego.** Przedmiot fabularny powinien mieć
  kategorię questową oraz osobno określoną politykę doręczenia. Rozważyć blokadę
  odrzucenia (X) w oknie łupu, po stronie klienta i autorytatywnie w silniku.
  Samo ukrycie przycisku nie wystarczy. Zwycięstwo z pełną torbą nie może utracić
  nagrody: sprawdzić istniejący mechanizm przepełnienia stosowany dla nagród
  dialogowych i rozważyć ten sam mechanizm dla łupu. Odebranie po ponownym
  połączeniu, zamknięciu klienta lub powtórzeniu pakietu musi być idempotentne.
- **Ochrona przed utratą.** Zweryfikować zgłoszoną istniejącą blokadę usuwania
  questowych itemów i objąć nią wszystkie drogi usuwania. Sprawdzić sprzedaż,
  handel, wyrzucanie oraz depozyt osobisty i klanowy. Ustalić osobno, co blokować,
  zamiast zakładać, że związanie z właścicielem zabezpiecza każdą operację.
- **Walka grupowa.** Rozważyć jawny tryb walki w kontekście dialogu/questa:
  osobista walka fabularna z wyłączonym dołączaniem grupy albo wspólna walka
  z osobistym przyznaniem nagrody uprawnionym graczom. Sprawdzić nie tylko
  rozpoczęcie, ale również dołączanie do trwającej walki i właściciela łupu.
  Nie wyłączać automatycznie wszystkich walk dialogowych w grupie: walka
  o Mitrylową łapę do teleportu do Torneg jest kontrprzykładem; kategorię,
  handlowalność i wymagania tego przedmiotu trzeba dopiero potwierdzić.
- **Powiązanie itemu z questem.** Rozważyć przypisanie instancji przedmiotu do
  questa i konkretnego przebiegu (quest/run), a nie wyłącznie flagi na BaseItem.
  Ten sam szablon może być używany przez kilka zadań albo istnieć poza questem.
  Zapisywać źródło otrzymania, właściciela i ilość; rozstrzygnąć stosowanie,
  rozdzielanie i łączenie stacków o różnym pochodzeniu.
- **Reset postępu.** Przyszły reset administracyjny powinien usuwać wyłącznie
  instancje/ilości należące do resetowanego przebiegu, także z przepełnienia,
  depozytów i oczekującego łupu. Zachować inne questy i legalnie zdobyte kopie.
  Uzgodnić obsługę resetu podczas walki/odbioru nagrody, ponowienie operacji,
  transakcję lub mechanizm uzgadniania oraz audyt. Oddzielić przedmioty
  pośrednie od końcowych nagród i świadomie ustalić ich zachowanie przy resecie.
- **Testy przyszłego kontraktu.** Odrzucony łup, pełne EQ, rozłączenie,
  przegrana, ponowienie walki, ponowiony pakiet, członkowie grupy z różnym
  etapem, próba kradzieży łupu, sprzedaż/depozyt oraz reset obejmujący tylko
  właściwy quest/run. Żadnej z tych ogólnych mechanik teraz nie implementować.
