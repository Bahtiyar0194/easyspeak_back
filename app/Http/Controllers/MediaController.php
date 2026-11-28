<?php

namespace App\Http\Controllers;

use Illuminate\Support\Facades\Response;
use Iman\Streamer\VideoStreamer;
use App\Models\MaterialType;
use App\Models\Language;
use App\Models\MediaFile;
use App\Models\UploadConfiguration;
use File;
use Storage;
use DB;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

use App\Services\UploadFileService;
use App\Services\VideoThumbnailService;
use App\Jobs\ProcessVideoJob; // не удаляй

class MediaController extends Controller
{
    protected $uploadFileService;
    protected $videoThumbnailService;

    public function __construct(Request $request, UploadFileService $uploadFileService, VideoThumbnailService $videoThumbnailService)
    {
        $this->uploadFileService = $uploadFileService;
        $this->videoThumbnailService = $videoThumbnailService;
    }

    public function get_attributes(Request $request){    
        $language = Language::where('lang_tag', '=', $request->header('Accept-Language'))->first();

        $totalDiskSpace = disk_total_space("/");
        $freeDiskSpace = disk_free_space("/");
        $usedDiskSpace = $totalDiskSpace - $freeDiskSpace;

        $disk = new \stdClass();
        $disk->total_space = round($totalDiskSpace / (1024 ** 3));
        $disk->free_space = round($freeDiskSpace / (1024 ** 3));
        $disk->used_space = round($usedDiskSpace / (1024 ** 3));
        
        $all_file_types = MaterialType::leftJoin('types_of_materials_lang', 'types_of_materials.material_type_id', '=', 'types_of_materials_lang.material_type_id')
        ->select(
            'types_of_materials.material_type_id',
            'types_of_materials.material_type_slug',
            'types_of_materials.icon',
            'types_of_materials_lang.material_type_name'
        )
        ->where('types_of_materials.show_status_id', '=', 1)
        ->where('types_of_materials.material_type_category', '=', 'file')
        ->where('types_of_materials_lang.lang_id', '=', $language->lang_id)
        ->distinct()
        ->orderBy('types_of_materials.material_type_id', 'asc')
        ->get();

        $attributes = new \stdClass();
        // Диск сервера — общий на всю платформу, школам его не показываем
        $attributes->disk = app(\App\Services\CourseAccess::class)->isSuperAdmin(auth()->user()) ? $disk : null;
        $attributes->all_file_types = $all_file_types;

        return response()->json($attributes, 200);
    }

    public function get_files(Request $request){
        $language = Language::where('lang_tag', '=', $request->header('Accept-Language'))->first();

        // Получаем параметры лимита на страницу
        $per_page = $request->per_page ? $request->per_page : 10;
        // Получаем параметры сортировки
        $sortKey = $request->input('sort_key', 'files.created_at');  // Поле для сортировки по умолчанию
        $sortDirection = $request->input('sort_direction', 'asc');  // Направление по умолчанию

        $files = MediaFile::leftJoin('types_of_materials', 'files.material_type_id', '=', 'types_of_materials.material_type_id')
        ->leftJoin('types_of_materials_lang', 'types_of_materials.material_type_id', '=', 'types_of_materials_lang.material_type_id')
        ->select(
            'files.file_id',
            'files.file_name',
            'files.target',
            'files.size',
            'files.processing',
            'files.material_type_id',
            'files.created_at',
            'files.school_id',
            'types_of_materials.icon',
            'types_of_materials.material_type_slug',
            'types_of_materials_lang.material_type_name'
        )
        ->where('types_of_materials_lang.lang_id', '=', $language->lang_id)
        ->where('files.show_on_library', 1)
        ->distinct()
        ->orderBy($sortKey, $sortDirection);

        // Библиотека школы: файлы платформы (только выбрать) и свои;
        // у суперадмина — файлы платформы
        $access = app(\App\Services\CourseAccess::class);
        $user = auth()->user();
        $access->scopeLibraryFiles($files, $user);

        // Фильтр по владельцу: platform — файлы EasySpeak, own — файлы школы
        if ($request->owner === 'platform') {
            $files->whereNull('files.school_id');
        } elseif ($request->owner === 'own') {
            $access->scopeOwnFiles($files, $user);
        }

        // Применяем фильтрацию по параметрам из запроса
        $file_name = $request->file_name;
        $material_type_slug = $request->material_type_slug;
        $material_types_id = $request->material_types;
        $created_at_from = $request->created_at_from;
        $created_at_to = $request->created_at_to;

        // Фильтрация по названию файла
        if (!empty($file_name)) {
            $files->where('files.file_name', 'LIKE', '%' . $file_name . '%');
        }

        // Фильтрация по типу файла
        if (!empty($material_type_slug)) {
            $files->where('types_of_materials.material_type_slug', '=', $material_type_slug);
        }

        // Фильтрация по типу файлов
        if (!empty($material_types_id)) {
            $files->whereIn('files.material_type_id', $material_types_id);
        }

        // Фильтрация по дате создания
        if ($created_at_from && $created_at_to) {
            $files->whereBetween('files.created_at', [$created_at_from . ' 00:00:00', $created_at_to . ' 23:59:59']);
        } elseif ($created_at_from) {
            $files->where('files.created_at', '>=', $created_at_from . ' 00:00:00');
        } elseif ($created_at_to) {
            $files->where('files.created_at', '<=', $created_at_to . ' 23:59:59');
        }

        $page = $files->paginate($per_page)->onEachSide(1);
        $page->getCollection()->transform(function ($file) use ($access, $user) {
            $file->is_platform = $file->school_id === null;
            $file->can_edit = $access->canEditFile($user, $file);
            return $file;
        });

        return response()->json($page, 200);
    }

    public function get_file_info(Request $request)
    {
        $language = Language::where('lang_tag', '=', $request->header('Accept-Language'))->first();

        $file = MediaFile::leftJoin('types_of_materials', 'files.material_type_id', '=', 'types_of_materials.material_type_id')
        ->leftJoin('types_of_materials_lang', 'types_of_materials.material_type_id', '=', 'types_of_materials_lang.material_type_id')
        ->select(
            'files.file_id',
            'files.file_name',
            'files.target',
            'files.size',
            'files.processing',
            'files.material_type_id',
            'files.created_at',
            'types_of_materials.icon',
            'types_of_materials.material_type_slug',
            'types_of_materials_lang.material_type_name'
        )
        ->where('types_of_materials_lang.lang_id', '=', $language->lang_id)
        ->where('files.file_id', '=', $request->file_id)
        ->first();

        if (!isset($file)) {
            return response()->json(['status' => 'error', 'message' => 'File not found in DB'], 404);
        }

        // Чей файл и можно ли его заменять/конвертировать (кнопки в библиотеке)
        $schoolId = MediaFile::where('file_id', $file->file_id)->value('school_id');
        $file->is_platform = $schoolId === null;
        $file->can_edit = app(\App\Services\CourseAccess::class)
            ->canEditFile(auth()->user(), (object) ['school_id' => $schoolId]);

        return response()->json($file, 200);
    }

    public function get_file(Request $request)
    {
        $fileName = $request->file_name;

        $path = storage_path('app/public/' . $fileName);
        
        if (!File::exists($path)) {
            return response()->json(['status' => 'error', 'message' => 'File not found'], 404);
        }

        if (pathinfo($fileName, PATHINFO_EXTENSION) === 'm3u8') {
            // Если HLS готов — возвращаем сам master.m3u8
            return response()->file($path, [
                'Content-Type' => 'application/vnd.apple.mpegurl',
            ]);
        }

        $type = File::mimeType($path);
        $typeParts = explode('/', $type);

        // Если видео
        if (isset($typeParts[0]) && $typeParts[0] === 'video') {
            $response = VideoStreamer::streamFile($path);
        } 
        else {
            // Любой другой тип файла (например, изображение)
            $file = File::get($path);
            $response = Response::make($file, 200);
        }

        $response->header("Content-Type", $type);
        return $response;
    }

    public function add_file(Request $request){
        $rules = [
            'file_name' => 'required|string|min:2',
            'material_type_id' => 'required|numeric',
            'upload_file' => 'required|file'
        ];

        $validator = Validator::make($request->all(), $rules);

        if ($validator->fails()) {
            return response()->json($validator->errors(), 422);
        }

        $material_type = MaterialType::where('material_type_id', '=', $request->material_type_id)
        ->first();

        if (!$material_type) {
            return response()->json(['error' => 'Material type is not found'], 404);
        }

        $upload_config = UploadConfiguration::leftJoin('types_of_materials', 'upload_configuration.material_type_id', '=', 'types_of_materials.material_type_id')
        ->where('types_of_materials.material_type_slug', '=', $material_type->material_type_slug)
        ->select(
            'upload_configuration.max_file_size_mb',
            'upload_configuration.mimes'
        )
        ->first();
        
        $rules['upload_file'] = 'required|file|mimes:'.$upload_config->mimes.'|max_mb:'.$upload_config->max_file_size_mb;

        $validator = Validator::make($request->all(), $rules);

        if ($validator->fails()) {
            return response()->json($validator->errors(), 422);
        }

        $file = $request->file('upload_file');

        if($file){
            $file_name = $file->hashName();

            $new_file = new MediaFile();
            $new_file->file_name = $request->file_name;
            $new_file->target = $file_name;
            
            if($material_type->material_type_slug === 'video'){
                $new_file->processing = 1;
            }

            $new_file->size = $file->getSize() / 1048576;
            $new_file->material_type_id = $material_type->material_type_id;
            $new_file->save();

            $this->uploadFileService->uploadFile($file, $file_name, $material_type->material_type_slug);

            return response()->json($new_file, 200);
        }

        return response()->json('no_file', 400);
    }

    public function replace_file(Request $request){
        $rules = [
            'upload_file' => 'required|file'
        ];

        $validator = Validator::make($request->all(), $rules);

        if ($validator->fails()) {
            return response()->json($validator->errors(), 422);
        }

        $findFile = MediaFile::findOrFail($request->file_id);

        // Заменить можно только файл своей школы (суперадмин — файл платформы)
        if (!app(\App\Services\CourseAccess::class)->canEditFile(auth()->user(), $findFile)) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        $material_type = MaterialType::where('material_type_id', '=', $findFile->material_type_id)
        ->first();

        if (!$material_type) {
            return response()->json(['error' => 'Material type is not found'], 404);
        }

        $upload_config = UploadConfiguration::leftJoin('types_of_materials', 'upload_configuration.material_type_id', '=', 'types_of_materials.material_type_id')
        ->where('types_of_materials.material_type_slug', '=', $material_type->material_type_slug)
        ->select(
            'upload_configuration.max_file_size_mb',
            'upload_configuration.mimes'
        )
        ->first();
        
        $rules['upload_file'] = 'required|file|mimes:'.$upload_config->mimes.'|max_mb:'.$upload_config->max_file_size_mb;

        $validator = Validator::make($request->all(), $rules);

        if ($validator->fails()) {
            return response()->json($validator->errors(), 422);
        }

        $file = $request->file('upload_file');

        if($file){
            $file_name = $file->hashName();

            $fileBaseName = pathinfo($findFile->target, PATHINFO_FILENAME);

            $files = Storage::allFiles('public'); // включает подпапки

            foreach ($files as $f) {
                if (str_starts_with(basename($f), $fileBaseName)) {
                    Storage::delete($f);
                }
            }

            $findFile->target = $file_name;

            if($material_type->material_type_slug === 'video'){
                $findFile->processing = 1;
            }

            $findFile->size = $file->getSize() / 1048576;
            $findFile->save();

            $this->uploadFileService->uploadFile($file, $file_name, $material_type->material_type_slug);

            return response()->json($findFile, 200);
        }
    }

    public function convert_file(Request $request){

        $file = MediaFile::leftJoin('types_of_materials', 'files.material_type_id', '=', 'types_of_materials.material_type_id')
        ->select(
            'files.file_id',
            'files.school_id',
            'files.processing',
            'files.target',
            'types_of_materials.material_type_slug'
        )
        ->where('files.file_id', '=', $request->file_id)
        ->first();

        if (!isset($file)) {
            return response()->json(['status' => 'error', 'message' => 'File not found in DB'], 404);
        }

        // Конвертировать можно только файл своей школы (суперадмин — файл платформы)
        if (!app(\App\Services\CourseAccess::class)->canEditFile(auth()->user(), $file)) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        $path = storage_path('app/public/' . $file->target);

        if (!File::exists($path)) {
            return response()->json(['status' => 'error', 'message' => 'File not found in public folder'], 404);
        }

        if ($file->material_type_slug == 'video' && $file->processing === 0 && pathinfo($file->target, PATHINFO_EXTENSION) === 'mp4') {

            $saveFile = MediaFile::find($file->file_id);
            $saveFile->processing = 1;
            $saveFile->save();
            ProcessVideoJob::dispatch($file->target);
        }

        return response()->json('success', 200);
    }

    public function check_video(Request $request){

        $fileBaseName = pathinfo($request->file_name, PATHINFO_FILENAME);

        $video = MediaFile::where('target', 'LIKE', '%'. $fileBaseName . '%')
        ->select(
            'processing',
            'target'
        )
        ->first();

        if (!isset($video)) {
            return response()->json(['status' => 'error', 'message' => 'File not found in DB'], 404);
        }

        $path = storage_path('app/public/' . $video->target);

        if (!File::exists($path)) {
            return response()->json(['status' => 'error', 'message' => 'File not found in public folder'], 404);
        }

        $vttFile = storage_path('app/public/' . $fileBaseName. '_thumbs.vtt');

        if (File::exists($vttFile)) {
            $video->vtt = $fileBaseName. '_thumbs.vtt';
        }

        return response()->json($video, 200);
    }

    public function create_thumbnails(Request $request){

        $videos = MediaFile::where('material_type_id', '=', 1)
        ->get();

        foreach ($videos as $key => $video) {
            $fileBaseName = pathinfo($video->target, PATHINFO_FILENAME);
            $vttFile = storage_path('app/public/' . $fileBaseName. '_thumbs.vtt');

            if (!File::exists($vttFile)) {
                $videoFullPath = storage_path('app/public/' . $fileBaseName.'.mp4');

                if (File::exists($videoFullPath)) {
                    $this->videoThumbnailService->generateThumbnails($fileBaseName.'.mp4', $videoFullPath);
                }
            }
        }
    }
}
