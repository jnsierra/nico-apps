<?php

namespace App\Filament\Support;

use App\Models\PaymentProposal;
use App\Support\Money;
use DomainException;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Collection;

/**
 * The payments people reported from their links, on the page of the bill or crossing they are of.
 * Drawn by accounts/_proposals.
 */
trait ReviewsPayments
{
    /** @return array{0: string, 1: int} source and id of what this page is about */
    abstract protected function reviewTarget(): array;

    /** @return array<int, string> id => name of who can pay and receive */
    abstract protected function reviewPeople(): array;

    abstract protected function reviewCurrency(): string;

    /**
     * Creates the real payment.
     *
     * @param  array{from: int, to: int, amount: mixed, paid_on: string, note: ?string, receipt: ?string}  $payment
     *
     * @throws DomainException with a message for the owner when it cannot enter
     */
    abstract protected function enterPayment(array $payment): void;

    /** @return Collection<int, PaymentProposal> */
    protected function paymentProposals(): Collection
    {
        return PaymentProposal::of(...$this->reviewTarget())->pending()->orderBy('id')->get();
    }

    /** Only one of this page, and only while nobody has reviewed it. */
    private function paymentProposal(array $arguments): ?PaymentProposal
    {
        return PaymentProposal::of(...$this->reviewTarget())->pending()->whereKey($arguments['proposal'] ?? null)->first();
    }

    public function approvePaymentAction(): Action
    {
        return Action::make('approvePayment')
            ->label('Aprobar')
            ->icon(Heroicon::OutlinedCheck)
            ->size('sm')
            ->color('success')
            ->modalHeading('Aprobar el pago')
            ->modalDescription('Revisa y corrige lo que haga falta. Al aprobar entra a las cuentas de todos.')
            ->modalSubmitActionLabel('Aprobar')
            ->modalWidth('lg')
            ->fillForm(function (array $arguments): array {
                $proposal = $this->paymentProposal($arguments);

                return $proposal ? [
                    'from' => $proposal->from_id, 'to' => $proposal->to_id, 'amount' => $proposal->amount,
                    'paid_on' => $proposal->happened_on->toDateString(), 'note' => $proposal->notes,
                ] : [];
            })
            ->schema(fn (): array => [
                Select::make('from')->label('Quién paga')->options($this->reviewPeople())->required()
                    ->different('to')
                    ->validationMessages(['different' => 'Quien paga y quien recibe no pueden ser la misma persona.']),
                Select::make('to')->label('Quién recibe')->options($this->reviewPeople())->required(),
                MoneyInput::make('amount', $this->reviewCurrency())->label('Valor')->required()->minValue(0.01),
                DatePicker::make('paid_on')->label('Fecha')->required(),
                TextInput::make('note')->label('Nota')->maxLength(255),
            ])
            ->action(function (array $data, array $arguments): void {
                $proposal = $this->paymentProposal($arguments);
                try {
                    $proposal?->approve(fn () => $this->enterPayment([
                        'from' => (int) $data['from'], 'to' => (int) $data['to'], 'amount' => $data['amount'],
                        'paid_on' => $data['paid_on'], 'note' => $data['note'] ?? null, 'receipt' => $proposal->receipt,
                    ]));
                } catch (DomainException $problem) {
                    Notification::make()->danger()->title('No se pudo aprobar')->body($problem->getMessage())->send();
                }
            });
    }

    public function rejectPaymentAction(): Action
    {
        return Action::make('rejectPayment')
            ->label('Rechazar')
            ->icon(Heroicon::OutlinedXMark)
            ->size('sm')
            ->color('danger')
            ->modalHeading('Rechazar')
            ->modalDescription('No entra a las cuentas. Quien lo envió lo verá como no aprobado en su enlace.')
            ->modalSubmitActionLabel('Rechazar')
            ->modalWidth('md')
            ->schema([Textarea::make('review_note')->label('Motivo (opcional, lo ve quien lo envió)')->rows(2)->maxLength(500)])
            ->action(function (array $data, array $arguments): void {
                $this->paymentProposal($arguments)?->reject($data['review_note'] ?? null);
            });
    }

    protected function paymentProposalsData(): array
    {
        return [
            'proposals' => $this->paymentProposals(),
            'proposalNames' => $this->reviewPeople(),
            'proposalMoney' => fn (PaymentProposal $proposal): string => Money::format(Money::toCents($proposal->amount), $this->reviewCurrency()),
        ];
    }
}
