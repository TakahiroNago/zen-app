<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;

/**
 * The search vector of a saved consultation. It is deleted with the consultation by the foreign key.
 */
#[Fillable(['zen_consultation_id', 'model', 'embedding'])]
#[Hidden(['embedding'])]
class ZenConsultationEmbedding extends Model {}
