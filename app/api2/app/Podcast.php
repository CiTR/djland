<?php

namespace App;

use Illuminate\Database\Eloquent\Model;

class Podcast extends Model
{
  protected $table = 'podcast_episodes';
  protected $fillable = array('playsheet_id', 'show_id', 'title', 'subtitle', 'summary', 'date', 'iso_date', 'show_id', 'url', 'length', 'author', 'active', 'duration');

  public function playsheet()
  {
    return $this->belongsTo('App\Playsheet');
  }
  public function show()
  {
    return $this->belongsTo('App\Show');
  }
  public function image()
  {
    return $this->hasOne('App\Upload', 'relation_id', 'id');
  }
  public function make_podcast()
  {
    $response = $this->make_audio();
    return $response;
  }
  public function overwrite_podcast()
  {
    $response = $this->overwrite_audio();
    return $response;
  }
  public function duration_from_playsheet()
  {
    $this->duration = strtotime($this->playsheet->end_time) - strtotime($this->playsheet->start_time);
    $this->save();
  }

  // The archiver assembles the whole clip before it sends the first byte: about
  // 25 seconds per hour of audio (measured Nov 2026: 48 s for 2 h, 73 s for
  // 3 h). A plain fopen() gives up after PHP's default_socket_timeout, 60 s by
  // default, so shows over about two hours silently got no audio (issue #280).
  // Wait as long as the config allows, keep going if the host closes the tab,
  // and log the reason when it still fails.
  private function openArchive($archive_url, $timeout)
  {
    set_time_limit(0);
    ignore_user_abort(true);
    $context = stream_context_create(array('http' => array('timeout' => $timeout)));
    $started = microtime(true);
    $handle = @fopen($archive_url, 'r', false, $context);
    $waited = round(microtime(true) - $started);
    if (!$handle) {
      $error = error_get_last();
      \Log::error("podcast {$this->id}: no response from the archiver after {$waited}s (timeout {$timeout}s): " . ($error ? $error['message'] : 'unknown error'));
      return false;
    }
    \Log::info("podcast {$this->id}: archiver started sending after {$waited}s");
    return $handle;
  }

  // Copies the archiver stream to the target file. Returns the byte count, or
  // false if the stream timed out part way, so a truncated clip is never
  // published as the episode.
  private function copyArchive($file_from_archive, $target_file)
  {
    $num_bytes = 0;
    while (!feof($file_from_archive)) {
      $buffer = fread($file_from_archive, 1024 * 16);
      if ($buffer === false) break;
      $num_bytes += fwrite($target_file, $buffer);
    }
    $meta = stream_get_meta_data($file_from_archive);
    if (!empty($meta['timed_out'])) {
      \Log::error("podcast {$this->id}: the archiver stopped sending after {$num_bytes} bytes");
      return false;
    }
    return $num_bytes;
  }

  private function make_audio()
  {
    require_once(dirname($_SERVER['DOCUMENT_ROOT']) . '/config.php');
    date_default_timezone_set('America/Vancouver');
    $timeout = isset($djland_archiver_timeout) ? $djland_archiver_timeout : 900;
    //Use the max_podcast_length Configuration Constant
    //Computes with hours * minutes * seconds
    if (($this->duration > $djland_max_podcast_length) || $this->duration < 0) {
      return "Duration Wrong";
    }
    //Date Initialization
    $start = strtotime($this->playsheet->start_time);
    $end = $start + $this->duration;
    $start_date =  date('d-m-Y%20G%3\Ai%3\As', $start);
    $end_date =  date('d-m-Y%20G%3\Ai%3\As', $end);
    $file_date = date('F-d-H-i-s', $start);
    $year = date('Y', $start);

    //Mon, 12 Jan 2015 18:00:00 -0800
    $iso_date = date('D, d M Y H:i:s O', $start);

    //Archiver URL to download from

    $archive_url = $url['archiver_request'] . "&startTime=" . $start_date . "&endTime=" . $end_date;

    //Strip Chars
    $strip = array('(', ')', "'", '"', '.', "\\", '/', ',', ':', ';', '@', '#', '$', '%', '&', '?', '!');

    $file_name = str_replace($strip, '', $this->playsheet->show->name);
    //Replace Chars
    $file_name = str_replace(array('\\', '/', "'", '"', ' '), '-', $file_name);
    $file_name = str_replace('&', 'and', $file_name);
    $file_name = html_entity_decode($file_name, ENT_QUOTES) . '-' . $this->id . '-' . $this->playsheet->id . '-' . $file_date . '.mp3';

    //Set ID3 Tags
    $tags = array(
      'title'         => array($this->title),
      'artist'        => array($this->playsheet->show->name),
      'album'         => array('CiTR Radio Podcasts'),
      'year'          => array($year),
      'genre'         => array($this->playsheet->show->primary_genre_tags),
      'comment'       => array('This podcast was created in part by CiTR Radio')
    );
    
    $target_dir = $path['audio_base'] . '/' . $year . '/';
    if (!file_exists($target_dir)) mkdir($target_dir, 0775);

    //$target_dir = 'audio/'.$year.'/';
    $target_file_name = $target_dir . $file_name;

    $target_url = $url['audio_base'] . '/' . $year . '/' . $file_name;
    
    //Get Audio from Archiver
    $file_from_archive = $this->openArchive($archive_url, $timeout);
    if (!$file_from_archive) {
      return array('error' => 'Could not get the on-air recording from the archiver. Save the playsheet again to retry.');
    }
    $target_file = fopen($target_file_name, 'wb');
    if (!$target_file) {
      fclose($file_from_archive);
      \Log::error("podcast {$this->id}: could not write {$target_file_name}");
      return array('error' => 'Could not write the podcast audio file on the server.');
    }
    $num_bytes = $this->copyArchive($file_from_archive, $target_file);
    fclose($target_file);
    fclose($file_from_archive);
    if ($num_bytes === false) {
      @unlink($target_file_name);
      return array('error' => 'The archiver stopped sending part way through. Save the playsheet again to retry.');
    }

    //Update the podcast object to reflect changes
    $this->url = $target_url;
    $this->length = $num_bytes;
    $this->iso_date = $iso_date;
    $this->save();
    \Log::info("podcast {$this->id}: wrote {$num_bytes} bytes to {$target_file_name}");
    $response = array();
    $response['audio'] = array('url' => $target_url, 'size' => $num_bytes, 'archive_url' => $archive_url);
    //Update XML to reflect new podcast creation
    $response['xml'] = $this->show->make_show_xml();
    return $response;
  }

  private function overwrite_audio()
  {
    require_once(dirname($_SERVER['DOCUMENT_ROOT']) . '/config.php');
    date_default_timezone_set('America/Vancouver');
    $timeout = isset($djland_archiver_timeout) ? $djland_archiver_timeout : 900;

    if (($this->duration > $djland_max_podcast_length) || $this->duration < 0) {
      return "Duration Wrong";
    }
    //Date Initialization
    $start = strtotime($this->playsheet->start_time);
    $end = $start + $this->duration;
    $year = date('Y', $start);
    $start_date =  date('d-m-Y+G%3\Ai%3\As', $start);
    $end_date =  date('d-m-Y+G%3\Ai%3\As', $end);

    //Archiver URL to download from
    $archive_url = $url['archiver_request'] . "&startTime=" . $start_date . "&endTime=" . $end_date;

    //Get File Name from URL. Note that we set target dir to end at audio so that we handle legacy files that are not sorted by year.

    $target_dir = $path['audio_base'] . '/' . $year . '/';
    if (!file_exists($target_dir)) mkdir($target_dir, 0775);


    if ($this->url != null) {
      $file_name = explode('/', $this->url, 7)[6];
    } else {
      $file_date = date('F-d-H-i-s', $start);
      //Strip Chars
      $file_name = str_replace($strip, '', $this->playsheet->show->name);
      //Replace Chars
      $file_name = str_replace(array('\\', '/', "'", '"', ' '), '-', $file_name);
      //Replace ampersand
      $file_name = str_replace('&', 'and', $file_name);
      $file_name = html_entity_decode($file_name, ENT_QUOTES) . '-' . $this->id . '-' . $this->playsheet->id . '-' . $file_date . '.mp3';
    }


    $target_file_name = $target_dir . $file_name;
    if (!file_exists($target_file_name)) fopen($target_file_name, 'w');

    //Get Audio from Archiver
    $file_from_archive = $this->openArchive($archive_url, $timeout);
    if (!$file_from_archive) {
      return array('error' => 'Could not get the on-air recording from the archiver. Try again in a few minutes.');
    }
    $target_file = fopen($target_file_name, 'wb');
    if (!$target_file) {
      fclose($file_from_archive);
      \Log::error("podcast {$this->id}: could not write {$target_file_name}");
      return array('error' => 'Could not write the podcast audio file on the server.');
    }
    $num_bytes = $this->copyArchive($file_from_archive, $target_file);
    fclose($target_file);
    fclose($file_from_archive);
    if ($num_bytes === false) {
      return array('error' => 'The archiver stopped sending part way through. Try again in a few minutes.');
    }

    $this->length = $num_bytes;
    $this->save();
    \Log::info("podcast {$this->id}: rewrote {$num_bytes} bytes to {$target_file_name}");
    $response = array();
    $response['audio'] = array('url' => $this->url, 'size' => $num_bytes);
    //Update XML to reflect new podcast data (Duration,filesize)
    $response['xml'] = $this->show->make_show_xml();
    return $response;
  }
}
