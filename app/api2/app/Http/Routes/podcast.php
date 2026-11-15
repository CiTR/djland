<?php

use App\Podcast as Podcast;
use App\Upload as Upload;
use App\Show as Show;

// make_podcast() and overwrite_podcast() return an array with an 'error' key
// when the audio could not be made, or a bare string for a bad duration. Send
// both as error responses, so the playsheet page stops reporting success for
// audio that was never made.
if (!function_exists('djland_podcast_audio_response')) {
  function djland_podcast_audio_response($result)
  {
    if (is_array($result) && isset($result['error'])) {
      return Response::json(array('message' => $result['error']), 502);
    }
    if (is_string($result)) {
      return Response::json(array('message' => $result), 422);
    }
    return $result;
  }
}

Route::group(array('prefix' => 'podcast'), function () {
  Route::put('/', function () {
    $podcast = Podcast::create((array) Input::get()['podcast']);
    $podcast->duration_from_playsheet();
    return Response::json(array('id' => $podcast->id));
  });
  Route::group(array('prefix' => '{id}'), function ($id = id) {
    Route::post('/', function ($id) {
      $podcast = Podcast::find($id);
      $podcast->update(Input::get()['podcast']);
    });
    Route::get('/audio', function ($id) {
      $podcast = Podcast::find($id);
      $result = $podcast->make_podcast();
      return djland_podcast_audio_response($result);
    });
    Route::post('/audio', function ($id) {
      if (Input::hasFile('audio')) {
        Log::info(' audio file received');
        $file = Input::file('audio');
        try {
          $upload = Upload::create(array('category' => 'episode_audio', 'relation_id' => $id, 'size' => $file->getClientSize(), 'file_type' => $file->getClientOriginalExtension()));
          return Response::json($upload->uploadAudio($file));
        } catch (InvalidArgumentException $iae) {
          return Response::json($iae->getMessage(), 500);
        }
      } else {
        Log::info('audio file not received. will crop from archive logger');
        try {
          $podcast = Podcast::find($id);
          if (!$podcast) {
            return Response::json('No podcast channel found', 500);
          }
          $result = $podcast->make_podcast();
          return djland_podcast_audio_response($result);
        } catch (InvalidArgumentException $iae) {
          return Response::json($iae->getMessage(), 500);
        }
      }
    });
    Route::post('/overwrite', function ($id) {
      $podcast = Podcast::find($id);
      $result = $podcast->overwrite_podcast();
      return djland_podcast_audio_response($result);
    });
    Route::group(array('prefix' => 'image'), function ($id) {
      //Gets podcast image
      Route::get('/', function ($id) {
        return Response::json(array('image' => Podcast::find($id)->image()));
      });
      //Uploads a podcast image
      Route::post('/', function ($id) {
        if (Input::hasFile('image')) {
          $file = Input::file('image');
          try {
            $upload = Upload::create(array('category' => 'episode_image', 'relation_id' => $id, 'size' => $file->getClientSize(), 'file_type' => $file->getClientOriginalExtension()));
            return Response::json($upload->uploadImage($file));
          } catch (InvalidArgumentException $iae) {
            return Response::json($iae->getMessage(), 500);
          }
        } else {
          return Response::json('No File', 500);
        }
      });
      Route::delete('/', function ($id) {
        Upload::where('relation_id', $id)->where('category', 'episode_image')->delete();
        $podcast = Podcast::find($id);
        $podcast->image = "";
        $podcast->save();
        return $podcast;
      });
    });
  });
});
