<?php

use App\Enums\EtatBibliotheque;
use App\Jobs\ControlerPair;
use App\Models\Bibliotheque;
use App\Services\Annuaire\AnnuaireHttp;
use App\Services\Annuaire\CadenceAnnonce;
use App\Services\Annuaire\ErreurAnnuaire;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    config([
        'babel.annuaire_url' => 'https://annuaire.example.test/babel',
        'babel.announce_secret' => 'secret-d-annonce-de-test',
        'babel.url_publique' => 'https://nous.example.test',
    ]);
    bibliothequeLocale();
});

const ANNONCE_EMPREINTE_A = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
const ANNONCE_EMPREINTE_B = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

function reponseAnnonce(array $pairs = [], array $en_plus = []): array
{
    return array_merge([
        'bibliotheque' => ['identifiant' => 'exemple', 'nom' => 'Nous', 'url' => 'https://nous.example.test',
            'empreinte_cle' => ANNONCE_EMPREINTE_A, 'contrat' => '1.1.0', 'en_ligne' => true, 'derniere_annonce_le' => '2026-12-02T09:00:00Z'],
        'pairs' => $pairs,
        'annonce_suivante_s' => 300,
        'avertissements' => [],
    ], $en_plus);
}

it("s'annonce avec l'URL seule dans le corps et le secret d'annonce en Bearer", function () {
    Http::fake(['*/annonce' => Http::response(reponseAnnonce())]);

    $this->artisan('babel:annoncer')->assertSuccessful();

    Http::assertSent(fn (Request $r) => $r->method() === 'POST'
        && $r->url() === 'https://annuaire.example.test/babel'.AnnuaireHttp::CHEMIN_ANNONCE
        && $r->header('Authorization') === ['Bearer secret-d-annonce-de-test']
        && $r->data() === ['url' => 'https://nous.example.test']);
});

it("annonce l'URL sans /api/v1 ni barre finale, même si on l'a écrite avec", function () {
    config(['babel.url_publique' => 'https://nous.example.test/api/v1/']);
    Http::fake(['*/annonce' => Http::response(reponseAnnonce())]);

    $this->artisan('babel:annoncer')->assertSuccessful();

    Http::assertSent(fn (Request $r) => $r['url'] === 'https://nous.example.test');
});

it('accepte BABEL_ANNUAIRE écrit avec ou sans /api/v1', function (string $base) {
    config(['babel.annuaire_url' => $base]);
    Http::fake(['*' => Http::response(reponseAnnonce())]);

    $this->artisan('babel:annoncer')->assertSuccessful();

    Http::assertSent(fn (Request $r) => $r->url() === 'https://annuaire.example.test/babel/api/v1/annonce');
})->with(['https://annuaire.example.test/babel', 'https://annuaire.example.test/babel/', 'https://annuaire.example.test/babel/api/v1']);

it("range les pairs de l'annuaire (en_ligne, empreinte de clé), sans nous y remettre", function () {
    Http::fake(['*/annonce' => Http::response(reponseAnnonce([
        ['identifiant' => 'exemple', 'nom' => 'Nous', 'url' => 'https://nous.example.test', 'empreinte_cle' => ANNONCE_EMPREINTE_A, 'contrat' => '1.1.0', 'en_ligne' => true],
        ['identifiant' => 'voisine', 'nom' => 'La voisine', 'url' => 'https://voisine.example.test/', 'empreinte_cle' => ANNONCE_EMPREINTE_B, 'contrat' => '1.1.0', 'en_ligne' => false],
        ['identifiant' => 'Mauvais Id', 'url' => 'https://x.example.test'],
        ['identifiant' => 'sans-schema', 'url' => 'ftp://x.example.test'],
        'pas un objet',
    ]))]);

    $this->artisan('babel:annoncer')->expectsOutputToContain('1 pair(s)')->assertSuccessful();

    expect(Bibliotheque::count())->toBe(2);
    $voisine = Bibliotheque::where('identifiant', 'voisine')->first();
    expect($voisine->url_actuelle)->toBe('https://voisine.example.test')
        ->and($voisine->nom)->toBe('La voisine')
        ->and($voisine->etat)->toBe(EtatBibliotheque::Inconnu)
        ->and($voisine->en_ligne_annuaire)->toBeFalse()
        ->and($voisine->empreinte_cle)->toBe(ANNONCE_EMPREINTE_B)
        ->and($voisine->cle_changee_le)->toBeNull()
        ->and($voisine->vue_annuaire_le)->not->toBeNull()
        ->and($voisine->est_locale)->toBeFalse();
});

it("date le changement de clé quand l'empreinte annoncée n'est plus la même (A9)", function () {
    Bibliotheque::factory()->create(['identifiant' => 'voisine', 'url_actuelle' => 'https://voisine.example.test', 'empreinte_cle' => ANNONCE_EMPREINTE_A]);
    Http::fake(['*/annonce' => Http::response(reponseAnnonce([
        ['identifiant' => 'voisine', 'url' => 'https://voisine.example.test', 'empreinte_cle' => ANNONCE_EMPREINTE_B, 'en_ligne' => true],
    ]))]);

    $this->artisan('babel:annoncer')->assertSuccessful();

    $voisine = Bibliotheque::where('identifiant', 'voisine')->first();
    expect($voisine->empreinte_cle)->toBe(ANNONCE_EMPREINTE_B)->and($voisine->cle_changee_le)->not->toBeNull();
});

it("met à jour l'URL d'un pair connu sans toucher à son état ni à son compteur", function () {
    Bibliotheque::factory()->create([
        'identifiant' => 'voisine', 'url_actuelle' => 'https://ancienne.example.test',
        'etat' => EtatBibliotheque::HorsLigne, 'echecs_consecutifs' => 3,
    ]);
    Http::fake(['*/annonce' => Http::response(reponseAnnonce([['identifiant' => 'voisine', 'url' => 'https://nouvelle.example.test', 'en_ligne' => true]]))]);

    $this->artisan('babel:annoncer')->assertSuccessful();

    $voisine = Bibliotheque::where('identifiant', 'voisine')->first();
    expect(Bibliotheque::where('identifiant', 'voisine')->count())->toBe(1)
        ->and($voisine->url_actuelle)->toBe('https://nouvelle.example.test')
        ->and($voisine->etat)->toBe(EtatBibliotheque::HorsLigne)
        ->and($voisine->echecs_consecutifs)->toBe(3);
});

it("affiche les avertissements de l'annuaire et prévient si l'identifiant diffère", function () {
    Http::fake(['*/annonce' => Http::response(reponseAnnonce([], [
        'bibliotheque' => ['identifiant' => 'biblio-des-sables', 'url' => 'https://nous.example.test'],
        'avertissements' => ['description trop longue'],
    ]))]);

    $this->artisan('babel:annoncer')
        ->expectsOutputToContain('description trop longue')
        ->expectsOutputToContain('biblio-des-sables')
        ->assertSuccessful();
});

it('relit la liste avec GET /pairs sans s\'annoncer (--lire)', function () {
    Http::fake(['*/pairs' => Http::response(['pairs' => [['identifiant' => 'voisine', 'url' => 'https://voisine.example.test', 'en_ligne' => true]]])]);

    $this->artisan('babel:annoncer', ['--lire' => true])->expectsOutputToContain('1 pair(s)')->assertSuccessful();

    Http::assertSent(fn (Request $r) => $r->method() === 'GET' && $r->url() === 'https://annuaire.example.test/babel/api/v1/pairs'
        && $r->header('Authorization') === ['Bearer secret-d-annonce-de-test']);
    Http::assertNotSent(fn (Request $r) => $r->method() === 'POST');
});

it("refuse clairement quand l'annuaire n'est pas configuré, sans rien envoyer", function () {
    config(['babel.annuaire_url' => null]);
    Http::fake();

    $this->artisan('babel:annoncer')->expectsOutputToContain('BABEL_ANNUAIRE')->assertFailed();

    Http::assertNothingSent();
});

it("refuse clairement quand le secret d'annonce manque, sans rien envoyer", function () {
    config(['babel.announce_secret' => '']);
    Http::fake();

    $this->artisan('babel:annoncer')->expectsOutputToContain('BABEL_SECRET_ANNONCE')->assertFailed();

    Http::assertNothingSent();
});

it("explique chaque erreur de l'annuaire par son code", function (int $statut, string $code, string $extrait) {
    Http::fake(['*/annonce' => Http::response(['erreurs' => [['code' => $code, 'champ' => null, 'message' => 'x']]], $statut)]);

    try {
        app(AnnuaireHttp::class)->annoncer('https://nous.example.test');
        $this->fail('Une ErreurAnnuaire était attendue.');
    } catch (ErreurAnnuaire $e) {
        expect($e->statut)->toBe($statut)->and($e->codeAnnuaire)->toBe($code)->and($e->getMessage())->toContain($code)->toContain($extrait);
    }

    $this->artisan('babel:annoncer')->expectsOutputToContain($code)->assertFailed();
    expect(Bibliotheque::count())->toBe(1);
})->with([
    [401, 'ERR_INVALID_ANNOUNCE_SECRET', 'BABEL_SECRET_ANNONCE'],
    [422, 'ERR_INVALID_PARAMETER', 'adresse privée'],
    [409, 'ERR_ALREADY_EXISTS', 'autre bibliothèque'],
    [502, 'ERR_PEER_UNREACHABLE', 'identite'],
    [422, 'ERR_IDENTITY_MISMATCH', 'BABEL_IDENTIFIANT'],
]);

it("échoue proprement quand l'annuaire répond de travers ou est injoignable", function (string $cas) {
    Http::fake(match ($cas) {
        'sans pairs' => ['*/annonce' => Http::response(['x' => 1])],
        'pas du JSON' => ['*/annonce' => Http::response('<html>', 200)],
        'annuaire injoignable' => fn () => throw new ConnectionException('timeout'),
    });

    $this->artisan('babel:annoncer')->assertFailed();
    expect(Bibliotheque::count())->toBe(1);
})->with(['sans pairs', 'pas du JSON', 'annuaire injoignable']);

it("suit annonce_suivante_s : pas de nouvelle annonce avant l'échéance", function () {
    Cache::flush();
    $cadence = app(CadenceAnnonce::class);
    expect($cadence->due())->toBeTrue(); // au démarrage : on annonce tout de suite

    Http::fake(['*/annonce' => Http::response(reponseAnnonce([], ['annonce_suivante_s' => 120]))]);
    $this->artisan('babel:annoncer')->assertSuccessful();

    expect($cadence->due())->toBeFalse();
    $this->travel(119)->seconds();
    expect($cadence->due())->toBeFalse();
    $this->travel(2)->seconds();
    expect($cadence->due())->toBeTrue();
});

it('respecte le Retry-After du 429 de l\'annuaire', function () {
    Cache::flush();
    Http::fake(['*/annonce' => Http::response(['erreurs' => [['code' => 'ERR_TOO_MANY_REQUESTS', 'champ' => null, 'message' => 'x']]], 429, ['Retry-After' => '45'])]);

    $this->artisan('babel:annoncer')->expectsOutputToContain('ERR_TOO_MANY_REQUESTS')->assertFailed();

    $cadence = app(CadenceAnnonce::class);
    expect($cadence->due())->toBeFalse();
    $this->travel(46)->seconds();
    expect($cadence->due())->toBeTrue();
});

it('dépose un contrôle par pair avec --controle', function () {
    Queue::fake();
    Http::fake(['*/annonce' => Http::response(reponseAnnonce([
        ['identifiant' => 'voisine', 'url' => 'https://voisine.example.test'],
        ['identifiant' => 'lointaine', 'url' => 'https://lointaine.example.test'],
    ]))]);

    $this->artisan('babel:annoncer', ['--controle' => true])->assertSuccessful();

    Queue::assertPushed(ControlerPair::class, 2);
});

it('planifie le contrôle des pairs et, si l\'annuaire est configuré, l\'annonce', function () {
    Artisan::call('schedule:list');

    expect(Artisan::output())->toContain('babel:annoncer')->toContain('babel:controler-pairs');
});
