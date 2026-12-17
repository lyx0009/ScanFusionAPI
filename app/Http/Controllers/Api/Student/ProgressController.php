<?php

namespace App\Http\Controllers\Api\Student;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ProgressController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $student = $request->user();

        $progress = DB::table('student_progress as sp')
            ->join('syllabus as s', 'sp.topic_id', '=', 's.id')
            ->join('subjects as sub', 's.subject_id', '=', 'sub.id')
            ->leftJoin('qr_codes as q', 's.id', '=', 'q.topic_id')
            ->where('sp.student_id', $student->id)
            ->orderByDesc('sp.updated_at')
            ->get([
                'sp.*',
                's.topic_title',
                's.week_number',
                'sub.id as subject_id',
                'sub.subject_name as subject_title',
                'q.token',
            ]);

        return response()->json(['data' => $progress]);
    }
}
