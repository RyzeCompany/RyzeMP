<?php

/*
 *
 *  ____            _        _   __  __ _                  __  __ ____
 * |  _ \ ___   ___| | _____| |_|  \/  (_)_ __   ___      |  \/  |  _ \
 * | |_) / _ \ / __| |/ / _ \ __| |\/| | | '_ \ / _ \_____| |\/| | |_) |
 * |  __/ (_) | (__|   <  __/ |_| |  | | | | | |  __/_____| |  | |  __/
 * |_|   \___/ \___|_|\_\___|\__|_|  |_|_|_| |_|\___|     |_|  |_|_|
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Lesser General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * @author PocketMine Team
 * @link http://www.pocketmine.net/
 *
 *
 */

declare(strict_types=1);

namespace pocketmine\network\mcpe\cache;

use pocketmine\color\Color;
use pocketmine\data\bedrock\BedrockDataFiles;
use pocketmine\data\bedrock\BiomeDefinitionSupplement;
use pocketmine\data\SavedDataLoadingException;
use pocketmine\network\mcpe\protocol\AvailableActorIdentifiersPacket;
use pocketmine\network\mcpe\protocol\BiomeDefinitionListPacket;
use pocketmine\network\mcpe\protocol\JigsawStructureDataPacket;
use pocketmine\network\mcpe\protocol\types\SerializableVoxelCells;
use pocketmine\network\mcpe\protocol\types\SerializableVoxelShape;
use pocketmine\network\mcpe\protocol\VoxelShapesPacket;
use pocketmine\network\mcpe\protocol\serializer\NetworkNbtSerializer;
use pocketmine\network\mcpe\protocol\types\biome\BiomeDefinitionEntry;
use pocketmine\network\mcpe\protocol\types\CacheableNbt;
use pocketmine\utils\Filesystem;
use pocketmine\utils\SingletonTrait;
use pocketmine\utils\Utils;
use pocketmine\world\biome\model\BiomeDefinitionEntryData;
use function count;
use function base64_decode;
use function get_debug_type;
use function is_array;
use function is_string;
use function json_decode;

class StaticPacketCache{
	use SingletonTrait;

	/**
	 * @phpstan-return CacheableNbt<\pocketmine\nbt\tag\CompoundTag>
	 */
	private static function loadCompoundFromFile(string $filePath) : CacheableNbt{
		return new CacheableNbt((new NetworkNbtSerializer())->read(Filesystem::fileGetContents($filePath))->mustGetCompoundTag());
	}

	/**
	 * @return list<BiomeDefinitionEntry>
	 */
	private static function loadBiomeDefinitionModel(string $filePath) : array{
		$biomeEntries = json_decode(Filesystem::fileGetContents($filePath), associative: true);
		if(!is_array($biomeEntries)){
			throw new SavedDataLoadingException("$filePath root should be an array, got " . get_debug_type($biomeEntries));
		}
		$biomeEntries = BiomeDefinitionSupplement::addDefinitions($biomeEntries);

		$jsonMapper = new \JsonMapper();
		$jsonMapper->bExceptionOnMissingData = true;
		$jsonMapper->bStrictObjectTypeChecking = true;
		$jsonMapper->bEnforceMapType = false;

		$entries = [];
		foreach(Utils::promoteKeys($biomeEntries) as $biomeName => $entry){
			if(!is_array($entry)){
				throw new SavedDataLoadingException("$filePath should be an array of objects, got " . get_debug_type($entry));
			}

			try{
				$biomeDefinition = $jsonMapper->map($entry, new BiomeDefinitionEntryData());

				$mapWaterColour = $biomeDefinition->mapWaterColour;
				$entries[] = new BiomeDefinitionEntry(
					(string) $biomeName,
					$biomeDefinition->id,
					$biomeDefinition->temperature,
					$biomeDefinition->downfall,
					0.0,
					0.0,
					0.0,
					0.0,
					$biomeDefinition->foliageSnow,
					$biomeDefinition->depth,
					$biomeDefinition->scale,
					new Color(
						$mapWaterColour->r,
						$mapWaterColour->g,
						$mapWaterColour->b,
						$mapWaterColour->a
					),
					$biomeDefinition->rain,
					count($biomeDefinition->tags) > 0 ? $biomeDefinition->tags : null,
				);
			}catch(\JsonMapper_Exception $e){
				throw new \RuntimeException($e->getMessage(), 0, $e);
			}
		}

		return $entries;
	}

	private static function make() : self{
		return new self(
			BiomeDefinitionListPacket::fromDefinitions(self::loadBiomeDefinitionModel(BedrockDataFiles::BIOME_DEFINITIONS_JSON)),
			AvailableActorIdentifiersPacket::create(self::loadCompoundFromFile(BedrockDataFiles::ENTITY_IDENTIFIERS_NBT)),
			self::loadJigsawStructureData()
		);
	}

	private static function loadJigsawStructureData() : JigsawStructureDataPacket{
		$json = json_decode(Filesystem::fileGetContents(\pocketmine\BEDROCK_DATA_PATH . "/jigsaw_structures-1.26.50.json"), true, flags: JSON_THROW_ON_ERROR);
		$encoded = is_array($json) ? ($json["nbtB64"] ?? null) : null;
		$nbt = is_string($encoded) ? base64_decode($encoded, true) : false;
		if($nbt === false){
			throw new SavedDataLoadingException("Invalid jigsaw structure fixture");
		}
		return JigsawStructureDataPacket::create(new CacheableNbt((new NetworkNbtSerializer())->read($nbt)->mustGetCompoundTag()));
	}

	private JigsawStructureDataPacket $jigsawStructureData;
	private ?VoxelShapesPacket $voxelShapes = null;

	public function getVoxelShapes() : VoxelShapesPacket{
		if($this->voxelShapes !== null){
			return $this->voxelShapes;
		}
		$data = json_decode(Filesystem::fileGetContents(\pocketmine\BEDROCK_DATA_PATH . "voxel_shapes-1.26.70.json"), true, flags: JSON_THROW_ON_ERROR);
		$shapes = [];
		foreach($data["shapes"] as $shape){
			$cells = $shape["cells"];
			$shapes[] = new SerializableVoxelShape(
				new SerializableVoxelCells($cells["x_size"], $cells["y_size"], $cells["z_size"], $cells["storage"]),
				$shape["x_coords"], $shape["y_coords"], $shape["z_coords"]
			);
		}
		return $this->voxelShapes = VoxelShapesPacket::create($shapes, array_column($data["names"], "id", "name"), 0);
	}

	/**
	 * $jigsawStructureData is optional so that code written for PocketMine-MP 5.44.3 keeps working: the vanilla rules
	 * from BedrockData are used when it isn't given.
	 */
	public function __construct(
		private BiomeDefinitionListPacket $biomeDefs,
		private AvailableActorIdentifiersPacket $availableActorIdentifiers,
		?JigsawStructureDataPacket $jigsawStructureData = null
	){
		$this->jigsawStructureData = $jigsawStructureData ?? self::loadJigsawStructureData();
	}

	public function getBiomeDefs() : BiomeDefinitionListPacket{
		return $this->biomeDefs;
	}

	public function getAvailableActorIdentifiers() : AvailableActorIdentifiersPacket{
		return $this->availableActorIdentifiers;
	}

	/**
	 * Vanilla jigsaw structure rules. Since 1.26.50 the client disconnects ("MissingStructureData") if it doesn't
	 * receive this before StartGamePacket.
	 */
	public function getJigsawStructureData() : JigsawStructureDataPacket{
		return $this->jigsawStructureData;
	}
}
