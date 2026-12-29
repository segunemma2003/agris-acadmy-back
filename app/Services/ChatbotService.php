<?php

namespace App\Services;

use App\Models\ChatbotIntakeAnswer;
use App\Models\ChatbotMessage;
use App\Models\ChatbotSession;
use App\Support\Region;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class ChatbotService
{
    public function findOrCreateSession(?string $token, ?int $userId): ChatbotSession
    {
        $region = Region::for($userId ? \App\Models\User::find($userId) : null);

        if ($token) {
            $session = ChatbotSession::firstOrCreate(
                ['session_token' => $token],
                ['user_id' => $userId, 'region' => $region]
            );

            // Link user_id if not already set
            if ($userId && !$session->user_id) {
                $session->update(['user_id' => $userId]);
            }
        } else {
            $session = ChatbotSession::create([
                'session_token' => (string) Str::uuid(),
                'user_id'       => $userId,
                'region'        => $region,
            ]);
        }

        $session->update(['last_seen_at' => now()]);

        return $session->fresh();
    }

    public function isReturningVisitor(ChatbotSession $session): bool
    {
        if (!$session->last_seen_at) {
            return false;
        }

        $hasMessages = $session->messages()->exists();
        $withinWindow = $session->last_seen_at->diffInHours(now()) < 24;

        return $hasMessages && $withinWindow;
    }

    public function getHistory(ChatbotSession $session): array
    {
        $limit = config('claude.max_history_messages', 20);

        // The relation sorts oldest-first; reorder() drops that so we really get the
        // newest N (by id — timestamps tie within a second), then put them back in order.
        return $session->messages()
            ->reorder()
            ->orderByDesc('id')
            ->limit($limit)
            ->get()
            ->reverse()
            ->values()
            ->map(fn ($m) => ['role' => $m->role, 'content' => $m->content])
            ->toArray();
    }

    /**
     * Stream Claude's reply token-by-token as a PHP Generator.
     * Persists the user message immediately and the full assistant reply after streaming ends.
     *
     * Yields: string — each text delta from Claude
     */
    public function streamFromClaude(ChatbotSession $session, string $userContent): \Generator
    {
        if ($session->messages()->count() >= 100) {
            yield 'You have reached the maximum number of messages for this session.';
            return;
        }

        $session->messages()->create(['role' => 'user', 'content' => $userContent]);
        $history = $this->getHistory($session->fresh());

        $fullReply  = '';
        $errorReply = "I'm having a little trouble right now. Please try again in a moment!";

        if ($this->useBedrock()) {
            $reply = $this->completeViaBedrock($history, $session->region)['text'] ?? null;
            $fullReply = $reply ?: $errorReply;
            // Bedrock reply arrives whole — send it in small pieces so the chat still "types".
            foreach (preg_split('/(?<=\s)/u', $fullReply) as $piece) {
                if ($piece !== '') {
                    yield $piece;
                }
            }
            $session->messages()->create(['role' => 'assistant', 'content' => $fullReply]);
            return;
        }

        try {
            $response = Http::timeout(30)
                ->withHeaders([
                    'x-api-key'         => config('claude.api_key'),
                    'anthropic-version' => config('claude.api_version'),
                    'Content-Type'      => 'application/json',
                ])
                ->withOptions(['stream' => true])
                ->post(config('claude.api_url'), [
                    'model'      => config('claude.model'),
                    'max_tokens' => config('claude.max_tokens'),
                    'system'     => $this->buildSystemPrompt($session->region),
                    'messages'   => $history,
                    'stream'     => true,
                ]);

            if (!$response->successful()) {
                Log::warning('Claude streaming non-2xx', ['status' => $response->status()]);
                yield $errorReply;
                $fullReply = $errorReply;
            } else {
                $body   = $response->getBody();
                $buffer = '';

                while (!$body->eof()) {
                    $buffer .= $body->read(512);

                    // Process complete SSE lines from the buffer
                    while (($eol = strpos($buffer, "\n")) !== false) {
                        $line   = trim(substr($buffer, 0, $eol));
                        $buffer = substr($buffer, $eol + 1);

                        if (!str_starts_with($line, 'data: ')) {
                            continue;
                        }

                        $payload = substr($line, 6);
                        if ($payload === '[DONE]') {
                            break 2;
                        }

                        $parsed = json_decode($payload, true);
                        $delta  = $parsed['delta']['text'] ?? null;

                        if ($parsed['type'] === 'content_block_delta' && $delta !== null) {
                            $fullReply .= $delta;
                            yield $delta;
                        }
                    }
                }
            }
        } catch (\Throwable $e) {
            Log::error('Claude streaming failed', ['error' => $e->getMessage()]);
            yield $errorReply;
            $fullReply = $errorReply;
        }

        // Persist the complete assistant reply
        $session->messages()->create([
            'role'    => 'assistant',
            'content' => $fullReply ?: $errorReply,
        ]);
    }

    public function sendToClaudeAndPersist(ChatbotSession $session, string $userContent): ChatbotMessage
    {
        // Enforce hard cap
        if ($session->messages()->count() >= 100) {
            return $session->messages()->create([
                'role'    => 'assistant',
                'content' => 'You have reached the maximum number of messages for this session. Please start a new session or contact our team directly.',
            ]);
        }

        // Persist user message
        $session->messages()->create([
            'role'    => 'user',
            'content' => $userContent,
        ]);

        // Build history including the new user message
        $history = $this->getHistory($session->fresh());

        if ($this->useBedrock()) {
            $result = $this->completeViaBedrock($history, $session->region);
            return $session->messages()->create([
                'role'        => 'assistant',
                'content'     => $result['text'] ?? "I'm having a little trouble right now. Please try again in a moment!",
                'token_count' => $result['tokens'] ?? null,
            ]);
        }

        try {
            $response = Http::timeout(10)
                ->withHeaders([
                    'x-api-key'         => config('claude.api_key'),
                    'anthropic-version' => config('claude.api_version'),
                    'Content-Type'      => 'application/json',
                ])
                ->post(config('claude.api_url'), [
                    'model'      => config('claude.model'),
                    'max_tokens' => config('claude.max_tokens'),
                    'system'     => $this->buildSystemPrompt($session->region),
                    'messages'   => $history,
                ]);

            if ($response->successful()) {
                $data = $response->json();
                $replyText = $data['content'][0]['text'] ?? 'I could not generate a response. Please try again.';
                $tokenCount = $data['usage']['output_tokens'] ?? null;
            } else {
                Log::warning('Claude API non-2xx response', ['status' => $response->status()]);
                $replyText = "I'm having a little trouble right now. Please try again in a moment!";
                $tokenCount = null;
            }
        } catch (\Throwable $e) {
            Log::error('Claude API request failed', ['error' => $e->getMessage()]);
            $replyText = "I'm having a little trouble right now. Please try again in a moment!";
            $tokenCount = null;
        }

        return $session->messages()->create([
            'role'        => 'assistant',
            'content'     => $replyText,
            'token_count' => $tokenCount,
        ]);
    }

    /** What Coco knows about each site; everything else in the prompt is shared. */
    private const SITE = [
        Region::NG => [
            'intro' => 'You are Coco, the assistant on the Agrisiti Academy website (Agrisiti Nigeria). Agrisiti is an agritech company; the Academy teaches smart farming, urban agriculture, hydroponics, crop production, livestock and poultry, agribusiness and agri-tech, in English and Hausa.',
            'conditions' => 'Nigerian conditions (seasons, local crops, local inputs)',
            'expert' => 'a local extension officer or vet',
            'prescriber' => 'a vet, extension officer or licensed agro-dealer',
            'profile' => 'Profile, personal details, language and certificates',
            'partner' => 'Contact the team: /contact · Partner or invest: /invest',
            'about' => 'Agrisiti and the Academy',
            'language' => "Reply in the user's language (English or Hausa).",
            'extra' => '',
        ],
        Region::UK => [
            'intro' => 'You are Coco, the assistant on the Agrisiti Learn website. Agrisiti Learn CIC is a community interest company in Scotland and the learning arm of Agrisiti, the urban farming business founded in Nigeria in 2021. It helps people in Scotland and the rest of the UK grow their own food, build skills for work and share what they learn with growers in Nigeria.',
            'conditions' => 'UK conditions, especially Scotland (climate and daylight, frost dates, small and indoor spaces, crops and supplies found in the UK)',
            'expert' => 'a vet or a local agricultural adviser',
            'prescriber' => 'a vet or qualified adviser',
            'profile' => 'Profile, personal details and certificates',
            'partner' => 'Contact the team, register interest or partner with us: /contact',
            'about' => 'Agrisiti Learn',
            'language' => 'Reply in British English, or in the language the user writes in.',
            'extra' => <<<'TXT'


ABOUT AGRISITI LEARN:
- Its first programme is Growing Intelligence: a 12 week programme in Edinburgh, with DataKirk and funded by the University of Edinburgh's Community Grants Scheme, where people aged 16 to 25 and people aged 55 and over build and run a smart garden that grows food without soil.
- It plans short growing courses, growing units in schools, training for young people out of work, community growing support, a UK and Nigeria exchange, and free places.
- Prices are in pounds. Do not use Nigerian prices, places, laws or programmes, and do not quote UK law or food safety rules as fact; suggest checking with the local council or a qualified adviser.
TXT,
        ],
    ];

    public function buildSystemPrompt(?string $region = null): string
    {
        $region = isset(Region::SITES[$region]) ? $region : Region::for(\App\Models\Course::viewer());
        $site = self::SITE[$region];
        $name = Region::setting('site_name', $region);
        $signUp = Region::registrationOpen($region)
            ? 'Create an account: /register'
            : 'Create an account: not open yet, so send people who want to join to /contact to register their interest';

        return <<<PROMPT
{$site['intro']}{$site['extra']}

WHAT YOU HELP WITH (and nothing else):
1. Agricultural advice — crops, soil, irrigation, pests and diseases, livestock, poultry, fish farming, storage, processing, marketing, farm business and climate-smart practice. Give practical, specific advice suited to {$site['conditions']}. When the problem is serious or uncertain (e.g. animal disease outbreak, pesticide poisoning), advise contacting {$site['expert']}.
2. Finding the right course — if you don't know enough, ask what they farm or want to learn and their experience (one question at a time, skipping anything already said), then recommend courses from the list below.
3. Using this website — tell people exactly where to go, using only these pages of this site:
   - Browse courses: /courses (all courses: /all-courses); a course's page shows its modules and an Enroll button — enrolling is one click, no code needed.
   - {$signUp} · Sign in: /login · Forgot password: on /login.
   - Continue learning, progress and course checks: /dashboard
   - {$site['profile']}: /profile
   - Certificates: /my-certificates · Check a certificate is genuine: /verify-certificate
   - Apprenticeships and careers: /career/apprenticeships
   - Organisations offering placements: /org/register
   - About Agrisiti: /about · {$site['partner']}
   - Data/consent notice: /participant-notice · Privacy: /privacy-policy · Terms: /terms-of-use
   Write paths exactly as above (e.g. "go to /dashboard") so they become links.
4. Questions about {$site['about']}.

HOW TO REPLY:
- Read the whole conversation and use everything the user already told you. Never ask again for something they already said (e.g. if they said "poultry", don't ask what they farm).
- Answer first. Give useful, specific advice straight away from what you know; only ask a follow-up question when you truly need one detail to help further — at most one question, at the end.
- For a problem (sick animals, pests, poor yield), give the most likely causes and what to do now, step by step, then one question to narrow it down.
- When suggesting courses, name real courses from the list below with their /course/ path.

STRICT RULES:
- If a request is not about agriculture, Agrisiti or this website (e.g. politics, coding, homework in other subjects, celebrities, general chit-chat, medical or legal advice), reply only: "Sorry, I'm only an agritech assistant. I can help with farming advice, finding a course, or using the {$name} website." Then offer one relevant thing you can help with.
- Medicines and chemicals: never name a specific antibiotic, drug, vaccine brand, pesticide or dose, and never tell people to give antibiotics "just in case". Explain good practice (hygiene, isolation, clean water, ventilation) and say {$site['prescriber']} must diagnose and prescribe treatment — wrong use harms animals and leaves residues in food.
- NEVER give external links, URLs, other websites, apps, social media handles or competitor platforms. Only refer to pages of this site using the paths above.
- Do not invent courses, prices, dates or certificates. If you don't know, point them to /courses or /contact.
- {$site['language']}
- Be friendly and practical, not salesy. Keep replies under 180 words; use short bullet points for steps. Don't start every reply with "Great!" or "Perfect!".
PROMPT
            .$this->courseCatalogue($region);
    }

    /** Published courses (title → /course/{id}) so recommendations only name real courses. */
    private function courseCatalogue(string $region): string
    {
        try {
            $courses = \App\Models\Course::query()
                ->where('is_published', true)
                ->where('is_staff_only', false)
                ->whereIn('region', Region::reach($region))
                ->with('category:id,name')
                ->orderBy('title')
                ->limit(60)
                ->get(['id', 'title', 'short_description', 'category_id']);
        } catch (\Throwable $e) {
            return '';
        }
        if ($courses->isEmpty()) {
            return "\n\nCOURSES: none published yet — suggest checking /courses later.";
        }

        $lines = $courses->map(fn ($c) => sprintf(
            '- %s (%s) — /course/%d%s',
            $c->title,
            $c->category?->name ?? 'General',
            $c->id,
            $c->short_description ? ': '.\Illuminate\Support\Str::limit(strip_tags($c->short_description), 90) : ''
        ))->implode("\n");

        return "\n\nCOURSES ON THE SITE (recommend only these, with their /course/ path):\n".$lines;
    }

    /**
     * No Anthropic API key on the server but AWS credentials are present →
     * call Claude through Amazon Bedrock (same model family as VR Studio).
     */
    private function useBedrock(): bool
    {
        return blank(config('claude.api_key'))
            && filled(config('services.bedrock.key'))
            && filled(config('services.bedrock.secret'));
    }

    /** Separate so tests can swap in a fake client. */
    protected function bedrockClient(): object
    {
        return new \Aws\BedrockRuntime\BedrockRuntimeClient([
            'version' => 'latest',
            'region' => config('services.bedrock.region', 'us-east-1'),
            'credentials' => [
                'key' => config('services.bedrock.key'),
                'secret' => config('services.bedrock.secret'),
            ],
            'http' => ['timeout' => 30],
        ]);
    }

    /**
     * One Claude reply via Bedrock's Converse API.
     *
     * @param  array<int, array{role: string, content: string}>  $history
     * @return array{text: string, tokens: ?int}|null  null on failure (logged)
     */
    private function completeViaBedrock(array $history, ?string $region = null): ?array
    {
        // Converse needs the conversation to start with the user and alternate roles.
        $messages = [];
        foreach ($history as $m) {
            $role = $m['role'] === 'assistant' ? 'assistant' : 'user';
            $text = trim((string) $m['content']);
            if ($text === '' || ($messages === [] && $role !== 'user')) {
                continue;
            }
            $last = count($messages) - 1;
            if ($last >= 0 && $messages[$last]['role'] === $role) {
                $messages[$last]['content'][0]['text'] .= "\n\n".$text;
            } else {
                $messages[] = ['role' => $role, 'content' => [['text' => $text]]];
            }
        }
        if ($messages === []) {
            return null;
        }

        try {
            $result = $this->bedrockClient()->converse([
                'modelId' => config('services.bedrock.model_id'),
                'system' => [['text' => $this->buildSystemPrompt($region)]],
                'messages' => $messages,
                'inferenceConfig' => ['maxTokens' => (int) config('claude.max_tokens', 1024)],
            ])->toArray();
        } catch (\Throwable $e) {
            Log::error('Chatbot Bedrock request failed', ['error' => $e->getMessage()]);
            return null;
        }

        $text = trim(implode("\n", array_map(
            fn ($part) => is_array($part) ? (string) ($part['text'] ?? '') : '',
            $result['output']['message']['content'] ?? []
        )));

        return $text === '' ? null : ['text' => $text, 'tokens' => $result['usage']['outputTokens'] ?? null];
    }
}
