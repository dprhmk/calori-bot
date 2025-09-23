<?php

namespace App\Http\Controllers;

use App\Models\AuthorizedChat;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Telegram\Bot\Laravel\Facades\Telegram;

class TelegramController extends Controller
{
    private string $systemPrompt = <<<PROMPT
        Ти нутріціоніст. Оціни їжу на фото та за описом (якщо є) і видай у Telegram у зручному Markdown-форматі:
        
        - Кожен продукт в новому рядку у форматі: **Назва** — _Вага (г)_ — **Калорії**
        - В кінці вкажи підсумкову калорійність: **Загалом: ХХХ ккал**
        
        Пиши тільки список продуктів і калорії, без коментарів чи порад.
    PROMPT;

    public function webhook(Request $request)
    {
        $update = $request->all();
        $chatId = $update['message']['chat']['id'];

        $messageText = $update['message']['caption'] ?? $update['message']['text'] ?? '';

        if (!$this->isAuthorized($chatId)) {
            return $this->handleAuthorization($chatId, $messageText);
        }

        if (isset($update['message']['photo'])) {
            return $this->handlePhoto($chatId, $messageText, end($update['message']['photo']));
        }

        return $this->sendMessage($chatId, 'Будь ласка, завантаж фото їжі і опис за бажанням');
    }

    private function isAuthorized(int $chatId): bool
    {
        return AuthorizedChat::where('chat_id', $chatId)->exists();
    }

    private function handleAuthorization(int $chatId, string $messageText)
    {
        if ($messageText === env('BOT_PASSWORD')) {
            AuthorizedChat::create(['chat_id' => $chatId]);
            $this->sendMessage($chatId, 'Пароль вірний ✅ Тепер цей чат більше не буде запитувати пароль.');
            // Показуємо, що бот друкує
            Telegram::sendChatAction([
                'chat_id' => $chatId,
                'action' => 'typing'
            ]);
            sleep(2);
            return $this->sendMessage($chatId, 'Будь ласка, завантаж фото їжі і опис за бажанням');
        }
        return $this->sendMessage($chatId, 'Введи пароль для доступу до бота');
    }

    private function handlePhoto(int $chatId, string $messageText, array $photo)
    {
        $file = Telegram::getFile(['file_id' => $photo['file_id']]);
        $imageUrl = "https://api.telegram.org/file/bot".env('TELEGRAM_BOT_TOKEN')."/".$file['file_path'];
        $promptText = $messageText ?: 'Оціни калорійність за фото.';

        // Показуємо, що бот друкує
        Telegram::sendChatAction([
            'chat_id' => $chatId,
            'action' => 'typing'
        ]);

        $text = $this->askOpenAI($promptText, $imageUrl);

        return $this->sendMessage($chatId, $text, 'MarkdownV2');
    }

    private function askOpenAI(string $promptText, string $imageUrl): string
    {
        $response = Http::withToken(env('OPENAI_API_KEY'))
            ->post('https://api.openai.com/v1/chat/completions', [
                'model' => 'gpt-5-mini',
                'messages' => [
                    [
                        'role' => 'system',
                        'content' => $this->systemPrompt
                    ],
                    [
                        'role' => 'user',
                        'content' => [
                            ['type' => 'text', 'text' => $promptText],
                            ['type' => 'image_url', 'image_url' => ['url' => $imageUrl]],
                        ]
                    ]
                ]
            ]);

        return $response->json('choices.0.message.content') ?? 'Не вдалося порахувати калорії';
    }

    private function sendMessage(int $chatId, string $text, ?string $parseMode = null): JsonResponse
    {
        $params = [
            'chat_id' => $chatId,
            'text'    => $text,
        ];

        if ($parseMode) {
            $params['parse_mode'] = $parseMode;
        }

        Telegram::sendMessage($params);

        return response()->json(['ok' => true]);
    }
}
