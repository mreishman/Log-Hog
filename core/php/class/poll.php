<?php
class poll
{
	public function getListOfFiles($data)
	{
		$path = rtrim($data["path"], "/".DIRECTORY_SEPARATOR);
		$directory = logPaths::resolve($path);
		$response = $data["response"];
		if ($directory === null || !is_dir($directory) || !is_readable($directory))
		{
			return $response;
		}
		foreach (scandir($directory) ?: [] as $name)
		{
			if ($name === '.' || $name === '..')
			{
				continue;
			}
			$fullPath = $path.DIRECTORY_SEPARATOR.$name;
			$resolved = logPaths::resolve($fullPath);
			if ($resolved === null)
			{
				continue;
			}
			if ($data["recursive"] === "true" && is_dir($resolved) && !is_link($fullPath))
			{
				$response = $this->getListOfFiles(array_replace($data, [
					"path" => $fullPath,
					"response" => $response,
				]));
			}
			elseif (is_file($resolved) && preg_match('/'.$data["filter"].'/S', $name)
				&& ($data["data"][$fullPath]["Include"] ?? "true") !== "false")
			{
				$response[] = $fullPath;
			}
		}
		return $response;
	}

	public function getFileSize($filename)
	{
		return (string) @filesize($filename);
	}

	public function convertToSize($TrimSize, $logSizeLimit)
	{
		if($TrimSize == "KB")
		{
			return $logSizeLimit * 1024;
		}
		elseif($TrimSize == "M")
		{
			return $logSizeLimit * (1000 * 1000);
		}
		elseif($TrimSize == "MB")
		{
			return $logSizeLimit * (1024 * 1024);
		}

		return $logSizeLimit * 1000;
	}

	public function trimLogLine($filename, $logSizeLimit, $buffer, $showErrorPhpFileOpen)
	{
		$lineCount = $this->getLineCount($filename);
		if ($lineCount > $logSizeLimit + $buffer)
		{
			$this->trimLogPhp($filename, $lineCount - $logSizeLimit, $showErrorPhpFileOpen);
		}
	}

	public function trimLogSize($filename, $logSizeLimit, $buffer, $showErrorPhpFileOpen)
	{
		for ($attempt = 0; $attempt < 5; $attempt++)
		{
			clearstatcache(true, $filename);
			$size = @filesize($filename);
			if ($size === false || $size <= $logSizeLimit + $buffer)
			{
				break;
			}
			$remove = 2;
			if ($size > 2 * $logSizeLimit && $attempt < 2)
			{
				$lineCount = $this->getLineCount($filename);
				$remove = max(0, (int) round($lineCount * (1 - 2 * $logSizeLimit / $size)));
			}
			if (!$this->trimLogPhp($filename, $remove, $showErrorPhpFileOpen))
			{
				break;
			}
		}
	}

	private function trimLogPhp($filename, $lineEnd, $showErrorPhpFileOpen)
	{
		$file = $showErrorPhpFileOpen === "false" ? @fopen($filename, 'r+b') : fopen($filename, 'r+b');
		if ($file === false)
		{
			return false;
		}
		try
		{
			if (!flock($file, LOCK_EX) || ($firstLine = fgets($file)) === false)
			{
				return false;
			}
			// Keep the first line and separator used by PHP log trimming.
			for ($skipped = 0; $skipped <= $lineEnd && fgets($file) !== false; $skipped++)
			{
			}
			$remaining = stream_get_contents($file);
			if ($remaining === false || !rewind($file))
			{
				return false;
			}
			$content = $firstLine."\n".$remaining;
			return fwrite($file, $content) === strlen($content) && ftruncate($file, strlen($content));
		}
		finally
		{
			fclose($file);
		}
	}

	public function tailWithGrep($filename, $sliceSize, $filter)
	{
		$file = @fopen($filename, "rb");
		if ($file === false)
		{
			return "Error - Maybe insufficient access to read file?";
		}
		$matches = new SplQueue();
		while (($line = fgets($file)) !== false)
		{
			if (str_contains($line, $filter))
			{
				$matches->enqueue(rtrim($line, "\r\n"));
				if ($matches->count() > $sliceSize)
				{
					$matches->dequeue();
				}
			}
		}
		fclose($file);
		return implode("\n", iterator_to_array($matches, false));
	}

	public function tail($filename, $sliceSize)
	{
		$data = $this->tailCustom($filename, max(1, (int) $sliceSize));
		return $data === false || $data === "" ? "Error - Maybe insufficient access to read file?" : $data;
	}

	public function readLines($filename, int $start, int $count)
	{
		$file = @fopen($filename, "rb");
		if ($file === false)
		{
			return "Error - Maybe insufficient access to read file?";
		}
		$output = '';
		for ($index = 0; $index < $start + $count && ($line = fgets($file)) !== false; $index++)
		{
			if ($index >= $start)
			{
				$output .= $line;
			}
		}
		fclose($file);
		return $output;
	}


	/**
	 * Slightly modified version of http://www.geekality.net/2011/05/28/php-tail-tackling-large-files/
	 * @author Torleif Berger, Lorenzo Stanco
	 * @link http://stackoverflow.com/a/15025877/995958
	 * @license http://creativecommons.org/licenses/by/3.0/
	 */
	private function tailCustom($filepath, $lines = 1)
	{
		$fileOpened = @fopen($filepath, "rb");
		if($fileOpened === false)
		{
			return false;
		}
		$buffer = $lines < 2 ? 64 : ($lines < 10 ? 512 : 4096);

		fseek($fileOpened, -1, SEEK_END);
		if(fread($fileOpened, 1) != "\n")
		{
			$lines -= 1;
		}

		$output = '';
		$chunk = '';
		while (ftell($fileOpened) > 0 && $lines >= 0)
		{
			$seek = min(ftell($fileOpened), $buffer);
			fseek($fileOpened, -$seek, SEEK_CUR);
			$chunk = fread($fileOpened, $seek);
			if ($chunk === false || $chunk === '')
			{
				fclose($fileOpened);
				return false;
			}
			$output = $chunk.$output;
			$lines -= substr_count($chunk, "\n");
			fseek($fileOpened, -strlen($chunk), SEEK_CUR);
		}
		while ($lines++ < 0)
		{
			$output = substr($output, strpos($output, "\n") + 1);
		}
		fclose($fileOpened);
		return trim($output);
	}

	public function getLineCount($filename)
	{
		$file = @fopen($filename, "rb");
		if ($file === false)
		{
			return 0;
		}
		$count = 0;
		while (($chunk = fread($file, 8192)) !== false && $chunk !== '')
		{
			$count += substr_count($chunk, "\n");
		}
		fclose($file);
		return $count;
	}
}
