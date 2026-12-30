<?php

/**
 * Only for the editor: tells it what the short names of LilaPHP are. Nothing loads this file.
 * At runtime `_core/bootstrap.php` creates them with class_alias().
 */

namespace {
    /**
     * Queries with bound parameters.
     *
     * @example
     * ```php
     * $notes = DB::fetchAll('SELECT * FROM notes WHERE user_id = ?', [Auth::id()]);
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/database.html#consultas
     */
    class DB extends \Core\Database
    {
    }

    /**
     * Client for OpenAI, Anthropic, Gemini, DeepSeek, Ollama and compatible APIs.
     *
     * @link https://seip25.github.io/LilaPHP/reference.html#ia
     */
    class AI extends \Core\AI
    {
    }
}

namespace Models {
    /**
     * Alias of Core\Model.
     *
     * @link https://seip25.github.io/LilaPHP/database.html#modelos
     */
    abstract class BaseModel extends \Core\Model
    {
    }
}
