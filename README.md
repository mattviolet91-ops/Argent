# Argent

Application privée de gestion d'argent de Matt (à la manière de Money Stats) :
comptes perso et pro, ce qui est gagné et dépensé, budgets, objectifs, dépenses
fixes, bilans de chaque semaine. Reliée à l'app de devis Matt's Couverture, qui lui
envoie chaque lundi les paiements reçus et les frais des chantiers.

- **Installation sur o2switch** : [docs/INSTALLATION.md](docs/INSTALLATION.md)
- **Adresse prévue** : `https://argent.matts-couverture.fr`

## Ce qu'elle fait

- Connexion (email + mot de passe), puis **code Argent** ou Face ID, redemandé après une
  heure sans activité (réglable) ; 5 codes faux = blocage 15 minutes + alerte.
- Comptes perso / pro (courant, livret, espèces…) avec leur solde et leur évolution.
- Gagné / dépensé / résultat par semaine, mois, année, vue Tout / Perso / Pro,
  comparaison avec la période d'avant, graphiques sur 12 mois.
- Ajout rapide (dépense, revenu, virement entre comptes), catégories, budgets
  mensuels, objectifs (épargne, encaissé, gain, plafond de dépenses).
- Dépenses et revenus fixes notés tout seuls, solde prévu en fin de mois.
- **Banques en direct** (`/banques`) : Qonto et myPOS reliés avec les clés du propriétaire
  (tapées dans l'app, gardées chiffrées, jamais réaffichées ; lecture seule). Opérations et
  soldes mis à jour toutes les 15 minutes (`app:argent-banques`), jamais en double : ligne de
  relevé, dépense fixe, paiement des devis ou saisie déjà là sont reconnus (montant et date).
  Paiements par carte en cours comptés puis corrigés, retraits versés au portefeuille
  d'espèces, virements entre ses deux banques reliés, liaison annulable
  (`BankSyncService`, `Services/Banks`). Un compte d'une autre banque ajouté dans Qonto (« Compte externe »,
  myPOS par exemple) arrive avec la clé Qonto. myPOS passe par son API Gateway
  (`https://api-gateway.mypos.com/`) : intégration « Account management » du Portail des
  partenaires, identifiants partenaire et marchand, jeton puis session ; une clé refusée n'est
  jamais réessayée toute seule (blocage après 3 refus). myPOS ne donne pas le solde : noté une
  fois, puis suivi.
- Import de relevés bancaires PDF (celui envoyé par la banque, même protégé : RC4 ou AES,
  mot de passe à taper s'il y en a un ; mises en page des banques courantes, relevés
  ré-imprimés en PDF), CSV ou OFX, plusieurs d'un coup (doublons écartés, même si les
  relevés se recouvrent), catégories apprises. Relevé non reconnu : la raison, et des
  détails techniques sans montant ni libellé à transmettre.
  CSV de n'importe quelle banque : séparateur, encodage, lignes d'avant le tableau,
  libellés sur plusieurs lignes ; colonnes reconnues à leur titre ou à leur contenu.
  PDF écrits lettre par lettre et relevés en anglais (« 1,234.56 EUR ») lus aussi.
  Montants à 3 décimales (« 9.690 ») distingués des milliers. Un import peut être annulé
  d'un coup (« Derniers imports »).
- Remise à zéro (Réglages, avec le code) : sauvegarde, puis toutes les données d'argent
  sont effacées ; connexion, code, Face ID et widgets gardés (`ResetService`).
  Compte ajouté depuis la page du relevé ; un compte neuf peut partir du solde du relevé.
  Contrôle au centime avec les soldes du relevé (ancien + opérations = nouveau, ou solde
  de chaque ligne) : sens corrigé, écart signalé, solde du compte calable sur la banque.
- Relevé d'un compte en PDF, d'un mois à un autre, avec le solde après chaque opération.
- Chantier choisi à l'import du relevé, ligne par ligne ou d'un coup sur toutes les
  sorties pro cochées (nouveau chantier créé en tapant son nom).
- Classement perso / pro de chaque opération : à l'import (proposition d'après vos
  choix précédents, la catégorie ou le compte), sur chaque mouvement, et page « À
  classer » pour les comptes mixtes (perso et pro sur le même compte).
- Abonnements repérés tout seuls dans les relevés (même commerçant, même montant,
  rythme régulier), proposés pour les Fixes.
- Tendances : « ce mois-ci, vous dépensez 30 % de plus en restaurants que
  d'habitude » (comparé aux 3 mois d'avant, aux mêmes jours).
- Calendrier : dépenses de chaque jour, échéances à venir (fixes, garanties,
  remboursements).
- Garanties et factures d'achat (photo ou PDF gardés en privé), rappel un mois
  avant la fin de la garantie.
- « Qui me doit quoi » : prêts, avances, emprunts et remboursements par personne,
  rappel si un remboursement tarde.
- Justificatifs (photo du ticket, PDF) sur n'importe quel mouvement, gardés en privé.
- Chantiers et projets : une étiquette sur des mouvements de toutes catégories donne
  le coût total, l'encaissé, la marge et le budget prévu.
- Notes de frais : dépense pro payée avec un compte perso, comptée en pro, suivie
  jusqu'au virement de remboursement.
- Hausse de prix d'un abonnement repérée à l'import du relevé (les Fixes suivent).
- Où va l'argent : à chaque rentrée (banque en direct, app de devis, saisie, relevé), une
  notification dit quoi en faire (garder sur le compte pro, se verser, mettre de côté) et
  où part l'argent ; la page donne le détail, toutes les dépenses par catégorie
  (essentiel, envies, activité) comparées à d'habitude, et où faire des économies.
  Une seule fois par rentrée, jamais pour un virement entre ses comptes ; la nuit, la
  notification attend 8 h 30. Sans montant sur l'écran verrouillé, sauf réglage contraire.
- Conseiller : bilan de santé financière noté sur 100 (épargne de précaution, taux
  d'épargne, endettement, découvert à venir, dépenses, activité pro), plan d'action des
  3 priorités et conseils chiffrés comme chez un conseiller (6 mois d'épargne pour un
  artisan, se verser un fixe quand les rentrées varient, 50/30/20, crédit le plus cher,
  factures en retard, abonnements, argent qui dort…). Calculé dans l'app, rien ne sort.
  Questionnaire « Faisons connaissance » (statut, rentrées, mois creux, foyer, logement,
  épargne ailleurs, prévoyance, retraite, projets, rapport au risque) : objectif d'épargne
  selon le profil, mois creux préparés à l'avance, seuils 2026 de la micro-entreprise
  (TVA, plafond, compte dédié), prévoyance, retraite, projets (capacité d'emprunt…).
  Une question à la fois sur la page : virements entre ses comptes arrivés par deux
  relevés (repérés, puis liés après confirmation), opération exceptionnelle à mettre à
  part, dépense sans catégorie, abonnement encore utile ou non, poste à réduire (budget
  fixé), mois faible à expliquer, et profil (priorité du moment, minimum pour vivre,
  crédits ailleurs, carnet de commandes, acompte, délais des clients, prix, marge,
  décennale, contrats à comparer, grosse dépense à venir…). Projets chiffrés puis
  transformés en objectifs. Sans réponse, rien n'est supposé ; les réponses qui
  vieillissent (carnet, prix…) sont redemandées. Combien se verser ce mois-ci, suivi des
  conseils (fait, plus tard) et évolution de la note.
- « Puis-je me le permettre ? » : solde le plus bas à venir avec un achat (en une
  ou plusieurs fois), budget, épargne habituelle.
- Crédits : capital restant, date de fin, intérêts restants, tableau d'amortissement,
  mensualité dans les Fixes.
- Patrimoine net sur 12 mois, comparaison avec le même mois l'an dernier, bilan
  du mois en PDF (pour le comptable).
- Mode hors ligne (à activer par appareil dans Réglages) : sans réseau, l'app
  s'ouvre avec le code sur un résumé gardé chiffré sur le téléphone (AES-GCM, clé
  de l'appareil chiffrée avec le code), et les dépenses notées sont ajoutées au
  retour du réseau, sans doublon. 10 codes faux hors ligne effacent ces données.
- Widgets iPhone (écran d'accueil et écran verrouillé) avec l'app gratuite Scriptable :
  solde et courbe sur 30 jours, mois en cours, budgets, échéances. Une clé par widget,
  créée avec le code Argent, montrée une fois et retirable ; montants masquables.
- Lien avec l'app de devis : paiements et frais copiés chaque lundi (clé en lecture
  seule), bilan de la semaine figé et notification.
- Mode discret (montants floutés), export Excel (CSV), sauvegarde chaque nuit,
  journal de sécurité, icône sur l'écran d'accueil, notifications.

## Technique

PHP 8.2+, Laravel 12, Blade, CSS et JavaScript maison (aucune compilation),
SQLite. Montants en centimes. Tests : `php artisan test`.

```bash
composer install
cp .env.example .env && php artisan key:generate
touch database/database.sqlite && php artisan migrate
php artisan app:create-user
php artisan serve
```
