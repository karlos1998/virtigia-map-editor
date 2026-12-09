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

## Audyt blokad postępu questów — worker i lista problemów administratora

Zaimplementowano osobny audyt bezpieczeństwa (`QuestSafety`), niezależny od
generatora poprawnej solucji. Worker buduje graf stanów gracza i szuka drogi
do zakończenia po przerwaniu rozmowy, śmierci, przegranej, nieodebraniu łupu,
utracie przedmiotu, depozycie oraz opuszczeniu lokacji. `GridPathfinder` to
wspólny backendowy BFS po czterech sąsiadach; `WorldNavigator` łączy regiony
przez skierowane przejścia, klucze i dostępne teleporty dialogowe. NPC blokują
pola, dekoracje nie blokują; moby są optymistycznie możliwe do pokonania.

Planowanie co 10 minut lub `quests:audit {world?} {--quest=} {--force}`.
Zmiany treści unieważniają raport; skan używa pełnego hasha danych i konfiguracji.
Wyniki są w osobnej liście „Problemy z questami” oraz zakładkach questa i dialogu.
Raport zawiera kroki, stan przed/po zdarzeniu, siatkę kolizji z blokującymi NPC,
wersję danych, założenia, ograniczenia i historię ocen administratora. MCP
`get_quest_safety_report` udostępnia te same zapisane wyniki bez zmian w grze.
Niepełny skan nie zamyka wcześniej znalezionych problemów.

Proces naprawy jest osobny od triage: zgłoszenie otwiera plan z pakietami,
zależnościami i alternatywami; wybrany wariant jest symulowany na kopii grafu.
Podgląd przed/po i ograniczenia są zatwierdzane przed utworzeniem szkicu MCP,
a zastosowanie wymaga osobnego działania. Hash świata/operacji, wersja audytora
i konfiguracja są ponownie sprawdzane we wspólnej ścieżce zastosowania przez UI
i MCP. Plan, akceptacja, zastosowanie i cofnięcie mają historię w bazie edytora.
Automatyczny przepis obejmuje rozpoznaną prostą wymianę bez checkpointu:
przenosi pobranie składników na końcowe potwierdzenie jako jeden pakiet.
Inne dialogi mogą dostać konkretny plan przez MCP. Symulacja napraw wspiera
precyzyjne patche dialogów; zmiany map, instancji i mechanik silnika pozostają
zadaniami do opracowania, nie są zastępowane zgadywanymi operacjami. Zależne
questy są badane do limitu kosztu, pozostałe są jawnie wymienione do sprawdzenia.

Granice modelu są jawne: brak rzeczywistego punktu odrodzenia, cykl życia
instancji, zależności od innych questów, sezony, wyposażone przedmioty,
współdzielone liczniki, ekonomia, grupowy przydział łupu i przepełnienie torby
oznaczają niepewność. Budżet stanów/czasu/geometrii daje wynik niepełny.
Nie opisujemy takiego wyniku jako dowodu poprawności. Ogólne mechaniki silnika
z poprzedniej sekcji pozostają odrębnymi decyzjami; audyt ich nie zmienia.

### Przypadek referencyjny: Retro, quest 11

„Odzyskaj zrabowany ładunek z karawany Alvara Vonikura”: Mroczny strażnik
(dialog 249, NPC 140, Opactwo piwnica 292, 24,24) zużywa sztylet 22057 przy
pierwszym przejściu za niego. Szef mrocznych typów (dialog 250, NPC 141, 29,22)
może zabić gracza przez SELF_KILL za odpowiedź „[ Przywal mu w nos. ]”, bez
zmiany kroku 43. Gracz odradza się bez sztyletu, a strażnik blokuje jedyne
dojście do szefa. Sama solucja poprawnej odpowiedzi nie ujawniała tej blokady.
Wdrożona poprawka dodaje powrót za strażnika na krokach 43 i 44, na (25,24),
bez ponownego sztyletu (change set 13cc6115-9bec-436a-942a-20cf2a76b3c5).
Ten przypadek jest testem regresji: rzeczywiste dialogi 249/250 i kolizje mapy
292 są w fixture. Test porównuje dawną blokadę z poprawionym powrotem; zakres
testu to wznowienie rozmowy z szefem, nie symulacja całego questa 11.

### Zakres i kontrakt analizy

- **Dojście do celu.** Pathfinder po siatce kolizji z uwzględnieniem blokujących
  NPC i skierowanych przejść między mapami. Połączyć go z grafem dialogów:
  teleportami, przejściem obok NPC, warunkami etapu/przedmiotów/poziomu oraz
  zużywaniem przedmiotów. Sama obecność NPC na mapie ani odległość w kratkach
  nie potwierdza dostępności. Sprawdzać drogę od wejść, punktów powrotu i
  odrodzenia do NPC, skrzyni czy miejsca walki. Odróżnić stałą blokadę NPC od
  potwora możliwego do pokonania; uwzględnić kierunek przejścia i wymagany klucz.
- **Stan gracza i zdarzenia.** Analizować krok questa, istotne przedmioty i ich
  ilości, flagi/liczniki oraz pozycję. Rozpatrywać poprawną ścieżkę, błędne
  odpowiedzi, SELF_KILL, przegraną w walce, śmierć poza dialogiem, przerwanie
  rozmowy i dobrowolne opuszczenie lokacji, również teleportem z przedmiotu.
  Dla osiągalnego stanu po takim zdarzeniu szukać drogi wznowienia zadania.
  Nie zakładać, że śmierć automatycznie cofa krok lub zwraca zużyty przedmiot.
- **Jednorazowy dostęp.** NPC teleportujący na specjalną mapę zabiera przedmiot,
  którego nie można zdobyć ponownie. Sprawdzić możliwość powrotu po śmierci,
  wyjściu, zwoju lub utracie instancji, także przed zakończeniem walk/rozmów.
  Uwzględnić stan instancji i zasady odrodzenia na podstawie rzeczywistego
  kontraktu silnika; brak tych danych ma oznaczać niepewność, nie dowód blokady.
- **Utrata przedmiotu potrzebnego później.** Jednorazowa nagroda z dialogu lub
  walki, wymagana na dalszym kroku, może być przedmiotem innym niż questowy.
  Zbadać zniszczenie, sprzedaż, handel, depozyt, odrzucenie łupu i pełną torbę
  według faktycznych ograniczeń danego przedmiotu. Sprawdzić ponowne źródła:
  dostępność dialogu na bieżącym kroku, ponowną walkę, sklep i możliwość odbioru.
  Odróżnić trwałą utratę od odłożenia w dostępnym depozycie. Nie zakładać, że
  przedmiot posiadany na poprawnej ścieżce pozostanie w EQ aż do oddania.
- **Granice i koszt.** Zacząć od ograniczonej analizy lokalnych zależności oraz
  kontrolowanych scenariuszy awarii, potem rozbudować wyszukiwanie stanów.
  Zbiorczo ładować dane świata, cache'ować trasy i unieważniać wyniki po zmianie
  map, kolizji, rozmieszczeń NPC, przejść, dialogów, questów lub źródeł itemów.
  Limit czasu/liczby stanów i nieobsłużona mechanika muszą dawać wynik
  „nie zbadano” albo „wymaga sprawdzenia”, nigdy fałszywe „bez problemów”.

### Wyniki dla administratora

- Osobna lista „Problemy z questami” w edytorze, niezależna od publicznej wiki
  i statusu kompletności solucji. Quest może mieć poprawną solucję i jednocześnie
  ostrzeżenie o blokadzie po śmierci. W widoku questa link do jego problemów.
- Dla zgłoszenia: świat, quest/krok, NPC/dialog/węzeł/opcja, mapa i współrzędne,
  wymagany lub utracony item, scenariusz prowadzący do blokady oraz powód braku
  powrotu. Pokazać odtwarzalne kroki i drogę na mapie, jeśli uda się ją ustalić.
- Rozdzielić potwierdzoną blokadę w obsługiwanym modelu, podejrzenie i brak
  danych. Zapisywać założenia, zakres analizy, czas i wersję danych/audytora.
  Nie sugerować, że sama statyczna analiza zastępuje test w grze.
- Statusy do rozważenia: nowe, potwierdzone, naprawione, świadomy wyjątek,
  fałszywy alarm. Po zmianach ponawiać analizę; deduplikować problem po
  przyczynie i zachować historię. Automatyczna diagnoza nie wdraża poprawek.

### Testy regresji i dalsze rozszerzenia

Objęte testami: quest 11 przed i po poprawce; przegrana przy zachowanym kroku; zużyty
bilet do mapy specjalnej i wyjście zwojem; utrata jednorazowego niequestowego
itemu; działające ponowne wydanie itemu lub ponowna walka; przedmiot odłożony
w depozycie; alternatywna droga wejścia; NPC blokujący jedyny korytarz; przejście
jednokierunkowe; brak danych o odrodzeniu i przekroczenie limitu analizy;
profile profesji, obie gałęzie minigry, timeout śmierci, wycofana edycja,
deduplikacja, historia, nieaktualny worker i niepełny skan. Dalsze rozszerzenia
kontraktu wymagają własnych fixture, szczególnie cyklu życia instancji,
uprawnień depozytu wielu postaci i osobistych nagród walk grupowych.

### Trwałe partie audytów i symulacji (2026-12-09)

Wdrożona kolejka `quest-audits` zapisuje uruchomienia, zadania, strony snapshotu
i checkpointy w centralnej bazie. Snapshot czyta tabele stronami, osobne zadania
weryfikują odczyt, a końcowy etap publikuje manifest. Licznik zmian i identyfikator
bazy świata unieważniają nieaktualny odczyt. Triggery obejmują INSERT/UPDATE/DELETE
w istniejących tabelach świata, także poza ORM. Zewnętrzny TRUNCATE, zmiana schematu
lub odtworzenie całej bazy wymagają operacyjnego unieważnienia snapshotów; sama
statyczna analiza nie zastępuje kontroli takich operacji administracyjnych.

Każdy quest ma osobne zadanie; wyszukiwanie stanów i próby przestrzenne zapisują
checkpointy między porcjami. Symulacja naprawy tworzy oddzielne zadania przed/po
i porównanie dla każdego powiązanego questa, bez dawnego limitu czterech questów.
W UI są postęp X/Y, kursory odczytu/analizy, błędy i ręczne wznowienie. Scheduler
co minutę odzyskuje wygasłe zadania i utracone wysyłki do Redis. Token oraz dzierżawa
chronią checkpointy i publikację raportu przed spóźnionym workerem. Ukończone etapy
nie są powtarzane. Limity rozmiaru/pamięci/czasu kończą analizę jawnym błędem lub
wynikiem niepełnym. Dane zakończonych uruchomień są sprzątane po siedmiu dniach,
z zachowaniem aktywnych odwołań i najnowszego gotowego snapshotu świata.

Aktualizacja przyrostowa: harmonogram dialogów i questów działa co 30 minut.
`quest-audits-supervisor` ma 10 procesów (min/max 10). Lekki job dla każdego
questa wyznacza bieżący zakres zależności: dialogi, etapy, przedmioty i ich
źródła/waluty, liczniki, NPC/blokady, mapy, teleporty, punkty odrodzenia i korytarze
przejść. Korytarze zachowują alternatywne drogi oraz wyjścia jednokierunkowe.
Ten sam zakres jest wejściem analizatora i podstawą hasha raportu. Nowe zależności
są odkrywane ponownie, więc nie opieramy się wyłącznie na starym wykazie ID.
Niezmieniony hash pozwala zachować raport bez ponownego wyszukiwania stanów.
Przekroczenie budżetu wyznaczania zakresu stosuje konserwatywny pełny model dla
danego questa i zapisuje niepewność, zamiast uznawać niepełny zakres za bezpieczny.

Gotowy snapshot jest niezmienny. Trwający audyt może dokończyć raport historyczny
po edycji świata; UI nie oznaczy go jako bieżący do czasu sprawdzenia zależności
na nowym snapshotcie. Starszy worker nie nadpisze nowszego raportu ani kompletnych
wyników niepełnym duplikatem tej samej wersji. Symulacje i zastosowanie napraw nadal
wymagają aktualnej wersji świata. Deploy oraz automatyczne odświeżenie po naprawie
nie wymuszają pełnego skanu. Zmiana wersji audytora wymaga jednorazowego przeliczenia;
w tej wersji przechodzimy na model 4 z hashem zależności. Snapshot nadal jest
budowany wspólnie dla świata; przyrostowo pomijana jest kosztowna analiza questów.
