<?php

namespace Ichiloto\Engine\Core\Menu\ShopMenu\Modes;

use Ichiloto\Engine\IO\ActionHints;
use Ichiloto\Engine\Audio\Enumerations\SystemSound;
use Exception;
use Ichiloto\Engine\Core\Menu\QuantitySelector;
use Ichiloto\Engine\Entities\Inventory\InventoryItem;
use Ichiloto\Engine\Entities\Inventory\InventoryIcon;
use Ichiloto\Engine\Entities\Party;
use Ichiloto\Engine\UI\Text\TerminalMenuRow;
use Ichiloto\Engine\IO\Enumerations\AxisName;
use Ichiloto\Engine\IO\Input;
use Ichiloto\Engine\Scenes\Game\States\ShopState;
use Ichiloto\Engine\Localization\Vocabulary;

/**
 * Represents the purchase confirmation mode.
 *
 * @package Ichiloto\Engine\Core\Menu\ShopMenu\Modes
 */
class PurchaseConfirmationMode extends ShopMenuMode
{
  /** Shared bounded quantity state used by stack-based menu workflows. */
  protected QuantitySelector $quantitySelector;

  public ?InventoryItem $item = null;
  /**
   * @var ShopMenuMode|null The previous mode.
   */
  public ?ShopMenuMode $previousMode = null;
  /**
   * @var int The quantity of the item to purchase.
   */
  public int $quantity {
    get {
      return $this->quantitySelector->quantity;
    }

    set {
      $this->quantitySelector->set($value);
    }
  }
  /**
   * @var int The maximum quantity of the item to purchase.
   */
  protected(set) int $maxQuantity = 99;
  public bool $canIncreaseQuantity {
    get => $this->canIncreaseQuantityBy(1);
  }
  public bool $canDecreaseQuantity {
    get => $this->quantity > $this->quantitySelector->minimum;
  }
  /**
   * @var int The total price of the purchase.
   */
  public int $totalPrice {
    get {
      $total = ($this->item?->price ?? 0) * $this->quantity;

      if ($this->previousMode instanceof ShopInventorySelectionMode) {
        return (int)round($total * $this->state->traderSellRate);
      }

      return (int)round($total * $this->state->traderBuyRate);
    }
  }
  protected string $symbol = 'G';
  /**
   * @var Party The party.
   */
  protected Party $party {
    get {
      return $this->state->getGameScene()->party;
    }
  }
  protected int $totalItemsUserCanBuy {
    get {
      return $this->maxQuantity - $this->state->detailPanel->possession;
    }
  }
  /**
   * @var bool True if the user is buying an item from the shop; otherwise, false.
   */
  protected bool $isUserPurchase {
    get {
      return $this->previousMode instanceof ShopMerchandiseSelectionMode;
    }
  }
  /**
   * @var bool True if the shop is buying an item from the user; otherwise, false.
   */
  protected bool $isShopPurchase {
    get {
      return $this->previousMode instanceof ShopInventorySelectionMode;
    }
  }

  public function __construct(ShopState $state)
  {
    parent::__construct($state);
    $this->quantitySelector = new QuantitySelector($this->maxQuantity);
  }

  /**
   * @inheritDoc
   * @throws Exception
   */
  public function update(): void
  {
    $this->handleNavigation();
    $this->handleActions();
  }

  /**
   * @inheritDoc
   */
  public function enter(): void
  {
    $this->state->mainPanel->setControlHints([ActionHints::resolvePair('up', 'down', 'Quantity'),
      ActionHints::resolve('confirm', 'Confirm'), ActionHints::resolve('cancel', 'Cancel')]);
    $this->state->infoPanel->setText(sprintf('Choose how many to %s.', $this->isShopPurchase ? 'sell' : 'purchase'));
    $this->quantitySelector = new QuantitySelector($this->maxQuantity);
    $this->symbol = Vocabulary::getTerm('currency.symbol', 'G');
    $this->updateWindowContent();
  }

  /**
   * @inheritDoc
   */
  public function exit(): void
  {
    $this->state->mainPanel->setHelp('');
  }

  /**
   * Handles navigation.
   *
   * @return void
   */
  protected function handleNavigation(): void
  {
    $v = Input::getAxis(AxisName::VERTICAL);
    $h = Input::getAxis(AxisName::HORIZONTAL);

    $adjustment = $this->quantitySelector->axisAdjustment($v, $h);

    if ($adjustment === 0) {
      return;
    }

    $changed = $adjustment > 0
      ? $this->increaseQuantity($adjustment)
      : $this->decreaseQuantity(abs($adjustment));

    if ($changed) {
      play_sound(SystemSound::CURSOR);
      $this->updateWindowContent();
    }
  }

  /**
   * @throws Exception
   */
  protected function handleActions(): void
  {
    if (Input::isButtonDown("cancel")) {
      if ($this->previousMode) {
        play_sound(SystemSound::CANCEL);
        $this->state->setMode($this->previousMode);
      }
    }

    if (Input::isButtonDown("confirm")) {
      play_sound(SystemSound::SHOP);
      $this->completeCheckout();
      $this->state->setMode($this->previousMode);
    }
  }

  /**
   * Increases the quantity of the item to purchase.
   *
   * @param int $amount The amount to increase the quantity by.
   */
  protected function increaseQuantity(int $amount = 1): bool
  {
    return $this->canIncreaseQuantityBy($amount) && $this->quantitySelector->adjust($amount);
  }

  private function canIncreaseQuantityBy(int $amount): bool
  {
    if ($this->item === null || $this->quantity >= $this->maxQuantity) { return false; }
    $newQuantity = $this->quantity + $amount;
    $newPriceTotal = $newQuantity * $this->item->price;

    if ($this->isUserPurchase) {
      if ($newPriceTotal > $this->party->accountBalance) {
        return false;
      }

      if ($newQuantity > $this->totalItemsUserCanBuy) {
        return false;
      }
    }

    if ($this->isShopPurchase) {
      if ($newQuantity > $this->state->detailPanel->possession) {
        return false;
      }
    }

    return true;
  }

  /**
   * Decreases the quantity of the item to purchase.
   *
   * @param int $amount The amount to decrease the quantity by.
   */
  protected function decreaseQuantity(int $amount = 1): bool
  {
    return $this->quantitySelector->adjust(-$amount);
  }

  /**
   * Updates the window content.
   *
   * @return void
   */
  public function updateWindowContent(): void
  {
    $width = min(51, $this->state->mainPanel->getContentWidth());
    $content = [
      "",
      TerminalMenuRow::compose($this->item === null ? 'N/A' : InventoryIcon::fromItem($this->item)->formatLabel($this->item->name),
        (string)$this->quantity, $width, prefix: ' ', separator: ' x ', valueWidth: 2),
      " -------------------------------------------------- ",
      TerminalMenuRow::compose('', "{$this->totalPrice} {$this->symbol}", $width, prefix: ' '),
    ];
    $content = array_pad($content, $this->state->mainPanel->contentHeight, '');


    $this->state->mainPanel->setContent($content);
    $this->state->mainPanel->render();
  }

  /**
   * Completes the checkout process.
   *
   * @return void
   * @throws Exception If the previous mode is not an instance of ShopMerchandiseSelectionMode.
   */
  public function completeCheckout(): void
  {
    if ($this->isUserPurchase) {
      $this->state->shop->sell($this->item, $this->quantity, $this->party);
      $this->state->accountBalancePanel->setBalance($this->party->accountBalance);
      $this->state->mainPanel->setItems($this->state->merchandise, $this->state->traderBuyRate);
      assert($this->previousMode instanceof ShopMerchandiseSelectionMode);
      $this->previousMode->updateItemsInPossession();
    }

    if ($this->isShopPurchase) {
      $this->state->shop->buy($this->item, $this->quantity, $this->party);
      $this->state->accountBalancePanel->setBalance($this->party->accountBalance);
      $this->state->mainPanel->setItems($this->state->sellableItems, $this->state->traderSellRate);
      $this->previousMode->updateItemsInPossession();
    }
  }
}
