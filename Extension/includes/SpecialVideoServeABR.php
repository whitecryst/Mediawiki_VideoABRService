<?php

use MediaWiki\MediaWikiServices;
use MediaWiki\Request\RequestContext;
use SMW\StoreFactory;
use SMW\Query\PrintRequest;
use SMW\DIProperty;
use SMW\Query\DescriptionFactory;
use SMW\DIWikiPage;
use SMW\Query\PrintRequestFactory;
use SMW\DataValueFactory;
use SMW\Query\PrintRequest\Deserializer;
#use Title;

class SpecialVideoServeABR extends SpecialPage {
    const FREEVIDEO_CATEGORYNAME = 'FreeVideo';
    const ALLOWEDGROUPS = ['paid', 'sysop'];
    const blackSegmentPath = "/mnt/storagebox/WarriorSection/Video/black.ts";

    public function __construct() {
        parent::__construct('VideoServeABR', '', true);
        ini_set('memory_limit', '512M');
    }

    function getVideoInfoFromTitle( Title $title ): string {
        $store = StoreFactory::getStore();
        $wikiPage = DIWikiPage::newFromTitle( $title );
        $semanticData = $store->getSemanticData($wikiPage);
        #echo var_dump($semanticData);
        $properties = $semanticData->getProperties();
        /*foreach ( $properties as $prop ) {
            echo 'KEY: ' . $prop->getKey()
            . ' | LABEL: ' . $prop->getLabel() . "\n";
        }*/
        $videoProperty = new DIProperty('Video');
        $values = $semanticData->getPropertyValues($videoProperty);
        foreach ($values as $value) {
            #echo "XX".$value->getSerialization() . "\n"; // prints URL, file name, or stored text
            return $value->getSerialization();
        }
        return "";
    }


    public function isFreeVideo( Title $title ): bool {
        $wikiPage = WikiPage::factory( $title );
        // Get the categories as an array of strings
        $categories = $title->getParentCategories();
        foreach ( $categories as $catTitle => $pageTitle ) {
            if ( $catTitle === self::FREEVIDEO_CATEGORYNAME ) {
                return true;
            }
        }
        return false;
    }

    function clientPrefersHls( WebRequest $request ): bool {
        $ua = strtolower( $request->getHeader('User-Agent') ?? '' );
        // Safari (macOS / iOS) → HLS
        if (strpos($ua, 'safari') !== false && strpos($ua, 'chrome') === false) {
            return true;
        }
        // iOS WebView / iPadOS
        if (strpos($ua, 'iphone') !== false ||
            strpos($ua, 'ipad') !== false) {
            return true;
        }
        return false;
    }

    // requestpath: requestBasePath/wikiPage/streamingformat/codec/file
    public function execute( $requestPath ) {
        #echo $requestPath;
        #$requestBasePath = 'https://kungfu-wiki.com/Special:VideoServeABR/';
        $basePath = '/mnt/storagebox/WarriorSection/Video';
        $this->setHeaders();
        $request = $this->getRequest();
        $user = $this->getUser();
        
        // -------- parse requestPath ---------
        $requestPath = trim($requestPath, '/');
        $parts = explode('/', $requestPath);
        /*
        Examples:
        Videos/WaistCut/dash/h264/manifest.mpd
        Videos/WaistCut/dash/h264/init-6.m4s
        Videos/WaistCut/hls/h264/maste.m3u8
        Videos/WaistCut/hls/h264/v0/seg-001.ts
        Videos/WaistCut/thumbnails/thumbs.vtt
        */

        // find stream root
        $dashIdx = array_search('dash', $parts);
        $hlsIdx  = array_search('hls', $parts);
        $thumbIdx = array_search('thumbnails', $parts);

        if ($dashIdx !== false || $hlsIdx !== false) {
            $idx = $dashIdx !== false ? $dashIdx : $hlsIdx;
            $wikipageTitleName = implode('/', array_slice($parts, 0, $idx));
            $streamFormat = $parts[$idx];          // dash | hls
            $codec = $parts[$idx + 1];             // h264
            $requestedFile = implode('/', array_slice($parts, $idx + 2));
            $isThumbnail = false;
        } elseif ($thumbIdx !== false) {
            $wikipageTitleName = implode('/', array_slice($parts, 0, $thumbIdx));
            $streamFormat = 'thumbnails';
            $requestedFile = implode('/', array_slice($parts, $thumbIdx + 1));
            $isThumbnail = true;
        } else {
            header('HTTP/1.1 404 Not Found');
            return;
        }

        /* -------------------------------------------------
        * 3. Build MediaWiki Title
        * ------------------------------------------------- */
        $wikiPageTitle = Title::newFromText( $wikipageTitleName );
        if ( !$wikiPageTitle instanceof Title ) {
            header('HTTP/1.1 404 Not Found');
            echo 'Invalid video page :'.$wikipageTitleName.$requestPath;
            return;
        }

        /* -------------------------------------------------
        * 4. Resolve SMW → video directory
        * ------------------------------------------------- */
        try {
            $videoFolder = $this->getVideoInfoFromTitle( $wikiPageTitle );
            if ( !$videoFolder ) {
                header('HTTP/1.1 404 Not Found');
                echo 'Video folder not defined in page:'.$wikipageTitleName;
                return;
            }
        } catch(\Throwable $e) {
            header('HTTP/1.1 404 Not Found');
            echo "Unable to load semanticdata from wikipage:$wikiPageTitle ".$e;
            return;
        }

        /* -------------------------------------------------
        * Access control
        * ------------------------------------------------- */
        $isFree = $this->isFreeVideo( $wikiPageTitle );
        $userIsRegistered = $user->isRegistered();
        $userHasRights = false;
        if ( $userIsRegistered ) {
            $groups = array_map( 'strtolower', $user->getGroups() );
            if ( array_intersect( self::ALLOWEDGROUPS, $groups ) ) {
                $userHasRights = true;
            }
        }
        $allowFull = $isFree || ( $userIsRegistered && $userHasRights );

        $isManifest = in_array($requestedFile, [
            'manifest.mpd',
            'master.m3u8'
        ], true);

        $isInit =
            str_starts_with($requestedFile, 'init-') &&
            (str_ends_with($requestedFile, '.mp4'));

        $isSegment =
            str_ends_with($requestedFile, '.m4s') ||
            str_ends_with($requestedFile, '.ts');
 
        


        /* -------------------------------------------------
        * HLS preview enforcement (index Replacement)
        * ------------------------------------------------- */
        if ( !$allowFull && $streamFormat === 'hls' && str_ends_with($requestedFile, 'index.m3u8')) {
            $playlistPath ="$basePath/$videoFolder/$streamFormat/$codec/$requestedFile";
            $this->servePreviewHlsPlaylist($playlistPath);
            return;
        }


        /* -------------------------------------------------
        * Preview control
        * ------------------------------------------------- */
        // restrict segment acceess beyond preview for dash  
        if (!$allowFull && $isSegment && $streamFormat === 'dash') {
            /* -------------------------------------------------
            * Dash
            * ------------------------------------------------- */
            $timeline = $this->getDashTimeline("$basePath/$videoFolder/$streamFormat/$codec/manifest.mpd");
            $previewLimitSeconds = $timeline['duration'] * 0.20;
            $segmentIndex = $this->getDashSegmentIndex($requestedFile);
            if ($timeline['type'] === 'timeline') {    
                $segment = $timeline['segments'][$segmentIndex] ?? null;
                $segmentStart = $segment['start'];    
            } else if ($timeline['type'] === 'fixed') {
                $segmentStart = $segmentIndex * $timeline['segmentDuration'];
            }
            if ($segmentStart && $segmentStart >= $previewLimitSeconds) {
                    header('HTTP/1.1 403 Forbidden');
                    header('kungfu-wiki-warriorsection: required');
                    exit;
            }
           
        // for hls, deliver black.ts after preview
        } elseif (!$allowFull && $isSegment && $streamFormat === 'hls') {

            /* -------------------------------------------------
            * HLS preview enforcement (segment blocking)
            * ------------------------------------------------- */
            // Example:
            // hls/h264/v3/seg_004.ts
            if (!preg_match('#^(v\d+)/seg_(\d+)\.ts$#', $requestedFile, $m)) {
                // not a media segment → let it pass
            } else {
                $variant = $m[1];              // v3
                $segmentIndex = (int)$m[2];    // 4
                $variantDir   = "$basePath/$videoFolder/$streamFormat/$codec/$variant";
                $playlistPath = "$variantDir/index.m3u8";
                if (is_file($playlistPath)) {
                    $timeline = $this->getHlsTimeline($playlistPath);
                    if (!empty($timeline['duration']) && !empty($timeline['segmentDuration'])) {
                        $previewLimitSeconds = $timeline['duration'] * 0.20;
                        $segmentStart        = $segmentIndex * $timeline['segmentDuration'];

                        if ($segmentStart >= $previewLimitSeconds) {
                            // Absolute fallback (should never happen)
                            header('HTTP/1.1 403 Forbidden');
                            header('kungfu-wiki-warriorsection: required');
                            exit;
                        }
                    } 
                }
            }
        }

        // build final path and deliver file
        if ($isThumbnail) {
            $path = realpath("$basePath/$videoFolder/thumbnails/$requestedFile");
        } else {
            $path = realpath("$basePath/$videoFolder/$streamFormat/$codec/$requestedFile");
        }

        if (!$path || strpos($path, realpath("$basePath/$videoFolder")) !== 0) {
            header('HTTP/1.1 404 Not Found');
            echo "path not found: $path";
            return;
        }
        if (!$isThumbnail && !in_array($streamFormat, ['dash', 'hls'], true)) {
            header('HTTP/1.1 404 Not Found');
            echo "unable to recognize streamformat from requestedpath";
            return;
        }

        if ($isInit) {
            header('Accept-Ranges: none');
            readfile($path);
            exit;
        }

        $this->streamFile( $path );
    }

    function getDashSegmentIndex(string $file): ?int {
        if (preg_match('/seg-\d+-(\d+)\.m4s$/', $file, $m)) {
            return (int)$m[1] - 1; // normalize to 0-based
        }
        return null;
    }

    function getHlsSegmentIndex(string $file): ?int {
        if (preg_match('/seg_(\d+)\.ts$/', $file, $m)) {
            return (int)$m[1];
        }
        return null;
    }

    private function parseIsoDuration(string $iso): float {

        // Supports PT#H#M#.#S
        $pattern = '/^P(?:T(?:(\d+)H)?(?:(\d+)M)?(?:(\d+(?:\.\d+)?)S)?)$/';

        if (!preg_match($pattern, $iso, $m)) {
            return 0.0;
        }

        $hours   = isset($m[1]) ? (float)$m[1] : 0.0;
        $minutes = isset($m[2]) ? (float)$m[2] : 0.0;
        $seconds = isset($m[3]) ? (float)$m[3] : 0.0;

        return ($hours * 3600) + ($minutes * 60) + $seconds;
    }


    private function getHlsTimeline(string $m3u8Path): array {
        static $cache = [];

        if (isset($cache[$m3u8Path])) {
            return $cache[$m3u8Path];
        }

        $lines = file($m3u8Path, FILE_IGNORE_NEW_LINES);
        $time = 0;
        $segments = [];
        $index = 0;
        $segmentDuration = null;
        foreach ($lines as $line) {
            if (str_starts_with($line, '#EXTINF:')) {
                $duration = (float)trim(str_replace(['#EXTINF:', ','], '', $line));
                if (!$segmentDuration) {
                    $segmentDuration = $duration;
                }
                $segments[$index] = $time;
                $time += $duration;
                $index++;
            }
        }

        return $cache[$m3u8Path] = [
            'duration' => $time,
            'segments' => $segments,
            'segmentDuration' => $segmentDuration
        ];
    }


    private function streamFile(string $path): void {

        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $mimeTypes = [
            'mp4'  => 'video/mp4',
            'm3u8' => 'application/vnd.apple.mpegurl',
            'ts'   => 'video/mp2t',
            'mpd'  => 'application/dash+xml',
            'm4s'  => 'video/iso.segment',
            'webm' => 'video/webm',
            'jpg'  => 'image/jpeg',
            'png'  => 'image/png',
            'vtt'  => 'text/vtt'
        ];

        header('Content-Type: ' . ($mimeTypes[$ext] ?? 'application/octet-stream'));
        if (in_array($ext, ['mp4', 'm4s'], true)) {
            header('Accept-Ranges: bytes');
        }


        $fileSize = filesize($path);
        $start = 0;
        $end = $fileSize - 1;

        if (isset($_SERVER['HTTP_RANGE'])) {
            if (preg_match('/bytes=(\d*)-(\d*)/', $_SERVER['HTTP_RANGE'], $m)) {
                if ($m[1] !== '') $start = (int)$m[1];
                if ($m[2] !== '') $end = (int)$m[2];
                header('HTTP/1.1 206 Partial Content');
                header("Content-Range: bytes $start-$end/$fileSize");
            }
        }
        header("Content-Length: " . ($end - $start + 1));
        

        $fp = fopen($path, 'rb');
        fseek($fp, $start);

        while (!feof($fp) && ftell($fp) <= $end) {
            echo fread($fp, 8192);
            flush();
        }

        fclose($fp);
        exit;
    }

    private function getDashTimeline(string $mpdPath): array {

        $xml = simplexml_load_file($mpdPath);
        if (!$xml) {
            return [];
        }

        $xml->registerXPathNamespace('mpd', 'urn:mpeg:dash:schema:mpd:2011');

        // Duration of full presentation
        $mpdDurationIso = (string)$xml['mediaPresentationDuration'];
        $totalDuration = $this->parseIsoDuration($mpdDurationIso);

        // Find first video AdaptationSet
        $adaptationSets = $xml->xpath('//mpd:AdaptationSet[@contentType="video"]');
        if (!$adaptationSets) {
            return [];
        }

        $adaptationSet = $adaptationSets[0];
        $representation = $adaptationSet->Representation[0];
        $segmentTemplate = $representation->SegmentTemplate ?? $adaptationSet->SegmentTemplate;

        if (!$segmentTemplate) {
            return [];
        }

        $timescale = (int)($segmentTemplate['timescale'] ?? 1);

        /* --------------------------------------------------
        * CASE 1: SegmentTimeline (variable durations)
        * -------------------------------------------------- */
        if (isset($segmentTemplate->SegmentTimeline)) {

            $segments = [];
            $time = 0.0;

            foreach ($segmentTemplate->SegmentTimeline->S as $s) {
                $repeat = (int)($s['r'] ?? 0);
                $dur = ((int)$s['d']) / $timescale;

                for ($i = 0; $i <= $repeat; $i++) {
                    $segments[] = [
                        'start' => $time,
                        'end'   => $time + $dur
                    ];
                    $time += $dur;
                }
            }

            return [
                'type'     => 'timeline',
                'duration' => $totalDuration,
                'segments' => $segments
            ];
        }

        /* --------------------------------------------------
        * CASE 2: Fixed duration segments
        * -------------------------------------------------- */
        if (isset($segmentTemplate['duration'])) {

            $segmentDuration =
                ((int)$segmentTemplate['duration']) / $timescale;

            return [
                'type'             => 'fixed',
                'duration'         => $totalDuration,
                'segmentDuration'  => $segmentDuration
            ];
        }

        return [];
    }

    private function servePreviewHlsPlaylist(string $playlistPath): void {

        $lines = file($playlistPath, FILE_IGNORE_NEW_LINES);
        if (!$lines) {
            header('HTTP/1.1 404 Not Found');
            exit;
        }

        // Compute total duration
        $durations = [];
        foreach ($lines as $line) {
            if (str_starts_with($line, '#EXTINF:')) {
                $durations[] = (float)trim(str_replace(['#EXTINF:', ','], '', $line));
            }
        }

        $totalDuration = array_sum($durations);
        $previewLimit  = $totalDuration * 0.20;

        $out = [];
        $time = 0.0;
        $i = 0;

        for ($n = 0; $n < count($lines); $n++) {
            $line = $lines[$n];
            $out[] = $line;

            if (str_starts_with($line, '#EXTINF:')) {
                $segDur = $durations[$i++] ?? 0;
                $time += $segDur;

                if ($time >= $previewLimit) {
                    $out[] = '#EXT-X-ENDLIST';
                    break;
                }
            }
        }

        header('Content-Type: application/vnd.apple.mpegurl');
        header('Cache-Control: no-store, no-cache, must-revalidate');
        echo implode("\n", $out);
        exit;
    }

}
