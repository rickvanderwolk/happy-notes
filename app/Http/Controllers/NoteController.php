<?php

namespace App\Http\Controllers;

use App\Helpers\CelebrationHelper;
use App\Helpers\EmojiHelper;
use App\Helpers\NoteDates;
use App\Helpers\ProgressHelper;
use App\Helpers\ViewerTimezone;
use App\Models\Note;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;

final class NoteController extends Controller
{
    /**
     * A single emoji never comes close to this. It only exists so the emojis column
     * cannot be used to store arbitrary blobs.
     */
    private const MAX_EMOJI_BYTES = 64;

    private const NOTES_PER_PAGE = 15;

    /**
     * The same new note saved again within this window is a double tap, not a second note.
     */
    private const REPEATED_SUBMIT_SECONDS = 10;

    /**
     * 2^31 - 1. Every intermediate value in the shuffle order stays below 2^62, so it fits a
     * signed 64-bit integer in both databases.
     */
    private const SHUFFLE_PRIME = 2147483647;

    public function index(
        Request $request,
        #[CurrentUser] User $user
    ): \Illuminate\View\View|\Illuminate\Contracts\View\View|\Illuminate\Http\Response {
        $selectedEmojis = $user->selected_emojis ?? [];
        $excludedEmojis = $user->excluded_emojis ?? [];

        $searchQuery = $user->search_query;
        $searchQueryOnly = $user->search_query_only;

        $notes = Note::query();

        if (!empty($searchQuery)) {
            $like = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $searchQuery) . '%';
            $notes->where(function ($query) use ($like) {
                $query->whereRaw("title LIKE ? ESCAPE '!'", [$like])
                    ->orWhereRaw("body_text LIKE ? ESCAPE '!'", [$like]);
            });
        }

        if (empty($searchQuery) || !$searchQueryOnly) {
            if (!empty($selectedEmojis)) {
                foreach ($selectedEmojis as $emoji) {
                    $notes->whereJsonContains('emojis', $emoji);
                }
            }
            if (!empty($excludedEmojis)) {
                foreach ($excludedEmojis as $emoji) {
                    $notes->whereJsonDoesntContain('emojis', $emoji);
                }
            }
        }

        // Only the columns a note card actually renders. 'progress' is its own column and
        // drives the progress bar, so it has to be listed explicitly. Leaving 'body' out
        // is the point: it is by far the largest column and the card never shows it.
        //
        // simplePaginate instead of paginate because the list uses infinite scroll and
        // hides the page links entirely. paginate() ran a COUNT(*) over the whole filtered
        // set on every load and then threw the result away, which with an emoji filter or
        // a search term means a second full scan for nothing.
        $columns = ['id', 'uuid', 'title', 'emojis', 'progress'];

        // id breaks ties, so notes saved within the same second cannot swap places between
        // two page requests and show up twice or not at all.
        $shuffleSeed = $this->shuffleSeed($request, $user);
        if (is_int($shuffleSeed)) {
            $notes->orderByRaw(
                '((id * ? + ?) % ?) * ((id * ? + ?) % ?) % ?',
                $this->shuffleOrderBindings($shuffleSeed)
            );
        } else {
            $notes->orderBy('updated_at', 'desc');
        }
        $notes = $notes->orderBy('id', 'desc');

        // Closing a note returns to the list at that note. Rather than the browser fetching
        // page after page until it shows up, return every page up to and including the one
        // holding it in one go, and say which page that was so infinite scroll continues
        // from there.
        if ($request->boolean('partial') && $request->filled('until')) {
            $page = max(1, $request->integer('page', 1));
            $position = (clone $notes)->pluck('uuid')->values()->search($request->string('until')->toString());

            if ($position === false) {
                return response()->view('notes.partials.cards', ['notes' => []])
                    ->header('X-Last-Page', (string) ($page - 1));
            }

            $lastPage = max($page, intdiv($position, self::NOTES_PER_PAGE) + 1);

            $notes = $notes
                ->offset(($page - 1) * self::NOTES_PER_PAGE)
                ->limit(($lastPage - $page + 1) * self::NOTES_PER_PAGE)
                ->get($columns);

            return response()->view('notes.partials.cards', compact('notes'))
                ->header('X-Last-Page', (string) $lastPage);
        }

        $notes = $notes->simplePaginate(self::NOTES_PER_PAGE, $columns);

        // Infinite scroll asks for the cards on their own. Same query, same partial as the
        // full page uses, so a scroll batch can never show a different set of notes than a
        // normal page load would.
        if ($request->boolean('partial')) {
            return view('notes.partials.cards', compact('notes'));
        }

        $this->celebrateAnniversary($user);

        return view('notes', compact('notes', 'shuffleSeed'));
    }

    /**
     * A list keeps the order it was opened with. Infinite scroll and coming back to a note
     * send that order along (0 for most recent first), so shuffling or saving a note in
     * another tab cannot change the order halfway through a list and show notes twice.
     */
    private function shuffleSeed(Request $request, User $user): ?int
    {
        $seed = $request->has('shuffle') ? $request->integer('shuffle') : $user->shuffle_seed;

        return is_int($seed) && $seed > 0 && $seed < self::SHUFFLE_PRIME ? $seed : null;
    }

    /**
     * A new seed per shuffle, kept with the user like the filter, so every device shows the
     * same order, and rather than in the URL: infinite scroll and coming back from a note ask
     * for the list again and need the same order to find their place.
     */
    public function shuffle(#[CurrentUser] User $user): \Illuminate\Http\RedirectResponse
    {
        $user->shuffle_seed = random_int(1, self::SHUFFLE_PRIME - 1);
        $user->save();

        return redirect()->route('notes.show');
    }

    public function unshuffle(#[CurrentUser] User $user): \Illuminate\Http\RedirectResponse
    {
        $this->stopShuffling($user);

        return redirect()->route('notes.show');
    }

    private function stopShuffling(User $user): void
    {
        if ($user->shuffle_seed !== null) {
            $user->shuffle_seed = null;
            $user->save();
        }
    }

    /**
     * A seeded order that is the same on every request and works in both SQLite and MySQL,
     * which share no seeded random function. Squaring makes it non-linear, so notes that
     * were written one after another do not keep following each other at a fixed distance.
     *
     * @return list<int>
     */
    private function shuffleOrderBindings(int $seed): array
    {
        $prime = self::SHUFFLE_PRIME;
        $offset = ($seed * 7919) % $prime;

        return [$seed, $offset, $prime, $seed, $offset, $prime, $prime];
    }

    public function show(Request $request, Note $note): \Illuminate\View\View|\Illuminate\Contracts\View\View
    {
        $note->body = $note->body === null ? null : json_decode($note->body, true);
        $dates = NoteDates::for($note, ViewerTimezone::fromRequest($request));

        return view('notes.show', compact('note', 'dates'));
    }

    public function create(): \Illuminate\View\View|\Illuminate\Contracts\View\View
    {
        return view('new');
    }

    public function store(Request $request, #[CurrentUser] User $user): \Illuminate\Http\RedirectResponse
    {
        $data = $request->validate([
            'title' => 'required|string',
            'selectedEmojis' => 'nullable|string',
        ]);

        $selectedEmojis = $this->sanitizeEmojis($request->input('selectedEmojis'));

        $emojisInTitle = EmojiHelper::getEmojisFromString($data['title']);
        $selectedEmojis = array_merge($selectedEmojis, $emojisInTitle);

        $selectedEmojis = array_values(array_unique($selectedEmojis));
        $this->requireEmojis($selectedEmojis);

        $title = EmojiHelper::getStringWithoutEmojis($data['title']);

        // A double tap on save sends the same note twice, often in parallel. The lock makes
        // the second request wait for the first, so it sees the note and keeps it at one.
        Cache::lock("note-store:{$user->id}", 10)->block(5, function () use ($user, $title, $selectedEmojis) {
            if ($this->isRepeatedSubmit($title, $selectedEmojis)) {
                return;
            }

            $note = new Note();
            $note->user()->associate($user);
            $note->title = $title;
            $note->emojis = $selectedEmojis;
            $note->save();

            $this->celebrateMilestone($user);
        });

        // A new note belongs at the top of the list, which a shuffled list would hide
        $this->stopShuffling($user);

        // Straight to the list rather than via 'dashboard': that redirects again, and the
        // flashed celebration would be gone before the list renders.
        return redirect()->route('notes.show');
    }

    /**
     * @param  list<string>  $emojis
     */
    private function isRepeatedSubmit(string $title, array $emojis): bool
    {
        return Note::query()
            ->where('title', $title)
            ->where('created_at', '>=', now()->subSeconds(self::REPEATED_SUBMIT_SECONDS))
            ->get()
            ->contains(fn (Note $note) => $note->emojis === $emojis);
    }

    public function destroy(Note $note): \Illuminate\Http\RedirectResponse
    {
        $note->delete();
        return redirect()->route('dashboard');
    }

    public function formTitle(Note $note): \Illuminate\View\View|\Illuminate\Contracts\View\View
    {
        return view('notes.form-title', [
            'item' => $note,
        ]);
    }

    public function storeTitle(Request $request, Note $note): \Illuminate\Http\RedirectResponse
    {
        $data = $request->validate([
            'title' => 'required|string',
        ]);

        $selectedEmojis = $note->emojis ?? [];
        $selectedEmojis = collect($selectedEmojis)->flatten()->unique()->values()->toArray();
        $emojisInTitle = EmojiHelper::getEmojisFromString($data['title']);
        $selectedEmojis = array_merge($selectedEmojis, $emojisInTitle);
        $selectedEmojis = array_values(array_unique($selectedEmojis));

        $note->title = EmojiHelper::getStringWithoutEmojis($data['title']);
        $note->emojis = $selectedEmojis;
        $note->save();

        return redirect()->route('note.show', ['note' => $note->uuid]);
    }

    public function formEmojis(Note $note): \Illuminate\View\View|\Illuminate\Contracts\View\View
    {
        return view('notes.form-emojis', [
            'item' => $note,
        ]);
    }

    public function storeEmojis(Request $request, Note $note): \Illuminate\Http\RedirectResponse
    {
        $request->validate([
            'selectedEmojis' => 'nullable|string',
        ]);

        $selectedEmojis = $this->sanitizeEmojis($request->input('selectedEmojis'));
        $this->requireEmojis($selectedEmojis);

        $note->emojis = $selectedEmojis;
        $note->save();
        return redirect()->route('note.show', ['note' => $note->uuid]);
    }

    /**
     * Emojis are how notes are found again, so a note always has at least one. An emoji
     * typed in the title counts too.
     *
     * @param  list<string>  $emojis
     */
    private function requireEmojis(array $emojis): void
    {
        if ($emojis === []) {
            throw ValidationException::withMessages([
                'selectedEmojis' => 'Pick at least one emoji.',
            ]);
        }
    }

    public function storeBody(
        Request $request,
        Note $note
    ): \Illuminate\Http\RedirectResponse|\Illuminate\Http\JsonResponse {
        // A type check, not a size limit: the editor always posts an object here, so this
        // can never reject a real save. No byte or block ceiling until editor.js can
        // actually report a rejected save back to the user.
        $request->validate([
            'body' => 'nullable|array',
        ]);

        $body = $request->input('body');

        if (empty($body)) {
            $note->body = null;
            $note->progress = null;
        } else {
            $selectedEmojis = $note->emojis ?? [];
            $selectedEmojis = collect($selectedEmojis)->flatten()->unique()->values()->toArray();
            if (!empty($body['blocks'])) {
                $bodyContent = array_map(fn ($block) => $block['data']['text'] ?? '', $body['blocks']);
                $bodyContent = implode(" ", $bodyContent);
                $emojisInBody = EmojiHelper::getEmojisFromString($bodyContent);
                $selectedEmojis = array_merge($selectedEmojis, $emojisInBody);
            }
            $selectedEmojis = array_values(array_unique($selectedEmojis));

            $note->body = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            $note->emojis = $selectedEmojis;
            $note->progress = ProgressHelper::getProgressFromNoteBody($body);
        }

        $note->save();

        // The editor autosaves in the background. Redirecting made it render and download
        // the whole note page on every keystroke pause, only to throw it away. The progress
        // goes along so the editor can update the progress bar without a second request.
        if ($request->expectsJson()) {
            return response()->json([
                'progress' => $note->progress,
                'edited' => NoteDates::for($note, ViewerTimezone::fromRequest($request))['edited'],
            ]);
        }

        return redirect()->route('note.show', ['note' => $note->uuid]);
    }

    /**
     * The emoji list arrives as a hidden input, so it is user input like any other and
     * cannot be trusted to contain emojis at all. This only ever drops values that are
     * not emojis, so it can never throw away something a user actually picked, and there
     * is deliberately no cap on how many emojis a note may carry.
     *
     * @return list<string>
     */
    private function sanitizeEmojis(mixed $value): array
    {
        $emojis = is_string($value) ? json_decode($value, true) : $value;

        if (!is_array($emojis)) {
            return [];
        }

        $sanitized = [];
        foreach (Arr::flatten($emojis) as $emoji) {
            if (
                is_string($emoji)
                && strlen($emoji) <= self::MAX_EMOJI_BYTES
                && EmojiHelper::getEmojisFromString($emoji) !== []
            ) {
                $sanitized[] = $emoji;
            }
        }

        return array_values(array_unique($sanitized));
    }

    /**
     * Only a milestone above the last celebrated one counts, so deleting a note and
     * writing a new one cannot trigger the same celebration twice.
     */
    private function celebrateMilestone(User $user): void
    {
        $count = Note::query()->count();

        if (!CelebrationHelper::isMilestone($count) || $count <= $user->celebrated_milestone) {
            return;
        }

        $user->celebrated_milestone = $count;
        $user->save();

        session()->flash('celebration', [
            'title' => "{$count} notes",
            'text' => CelebrationHelper::milestoneMessage($count),
            'emojis' => $this->celebrationEmojis(),
        ]);
    }

    private function celebrateAnniversary(User $user): void
    {

        if (session()->has('celebration') || !$user->created_at) {
            return;
        }

        $years = (int) floor($user->created_at->diffInYears(now()));

        if ($years <= $user->celebrated_anniversary) {
            return;
        }

        $user->celebrated_anniversary = $years;
        $user->save();

        // Every account starts with a welcome note, which says nothing about the user.
        $firstTitle = Note::query()
            ->where('title', '!=', User::welcomeNoteTitle())
            ->where('title', '!=', '')
            ->orderBy('created_at')
            ->orderBy('id')
            ->value('title');

        session()->now('celebration', [
            'title' => $years === 1 ? '1 year' : "{$years} years",
            'text' => $firstTitle
                ? "It all started with: “{$firstTitle}”"
                : 'Thanks for writing happy notes.',
            'emojis' => $this->celebrationEmojis(),
        ]);
    }

    /**
     * The confetti is made of the emojis the user picked most in their recent notes.
     * Not all_emojis: that also holds the ones from the welcome note, which the user
     * never chose themselves.
     *
     * @return list<string>
     */
    private function celebrationEmojis(): array
    {
        $counts = [];

        $notes = Note::query()
            ->where('title', '!=', User::welcomeNoteTitle())
            ->latest('id')
            ->limit(500)
            ->get(['emojis']);

        foreach ($notes as $note) {
            foreach (array_unique($note->emojis ?? []) as $emoji) {
                $counts[$emoji] = ($counts[$emoji] ?? 0) + 1;
            }
        }

        arsort($counts);

        return array_map('strval', array_slice(array_keys($counts), 0, 8));
    }
}
