<?php

declare(strict_types=1);

use ModernERP\MTConnect\CurrentValues;
use PHPUnit\Framework\TestCase;

final class CurrentValuesTest extends TestCase
{
    public function testScalarProjectionDoesNotNeedSequenceMetadata(): void
    {
        $values = CurrentValues::fromXml('<MTConnectStreams xmlns="urn:mtconnect.org:MTConnectStreams:2.0">
            <Streams><DeviceStream><ComponentStream>
            <Samples><Load dataItemId="1">0</Load></Samples>
            <Events><Execution dataItemId="exec"> ACTIVE </Execution>
            <Mode dataItemId="mode">UNAVAILABLE</Mode>
            <A dataItemId="x">1</A><B dataItemId="x">2</B><C dataItemId="x">3</C>
            <DataSet dataItemId="data"><Entry>1</Entry></DataSet></Events>
            <Condition><Fault dataItemId="fault">Hot</Fault></Condition>
            </ComponentStream></DeviceStream></Streams></MTConnectStreams>');
        self::assertSame('0', $values->value('1'));
        self::assertSame('ACTIVE', $values->value('exec'));
        foreach (['mode', 'x', 'data', 'fault', 'missing'] as $id) {
            try {
                $values->value($id);
                self::fail('Expected failure for '.$id);
            } catch (UnexpectedValueException $error) {
                self::assertNotEmpty($error->getMessage());
            }
        }
    }
}
