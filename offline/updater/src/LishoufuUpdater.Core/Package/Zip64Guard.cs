using System.Buffers.Binary;

namespace Lishoufu.Updater.Core.Package;

/// <summary>
/// D08 forbids ZIP64 in the first release. This detects the ZIP64 EOCD
/// locator/record and saturated 16/32-bit EOCD fields without scanning
/// compressed payload bytes for signatures.
/// </summary>
public static class Zip64Guard
{
    private const uint EocdSignature = 0x06054b50;
    private const uint Zip64LocatorSignature = 0x07064b50;
    private const int EocdMinSize = 22;
    private const int MaxComment = 65_535;
    private const int TailSize = EocdMinSize + MaxComment;

    public static void RejectIfZip64(Stream stream)
    {
        if (!stream.CanSeek)
        {
            throw new PackageException("zip64 check requires a seekable stream");
        }

        var length = stream.Length;
        if (length < EocdMinSize)
        {
            throw new PackageException("zip is too short");
        }

        var tailLength = (int)Math.Min(length, TailSize);
        var tail = new byte[tailLength];
        stream.Seek(length - tailLength, SeekOrigin.Begin);
        stream.ReadExactly(tail);

        var eocdOffset = FindEocd(tail);
        if (eocdOffset < 0)
        {
            throw new PackageException("zip EOCD not found");
        }

        var eocd = tail.AsSpan(eocdOffset);
        var entryCount = BinaryPrimitives.ReadUInt16LittleEndian(eocd.Slice(10, 2));
        var centralSize = BinaryPrimitives.ReadUInt32LittleEndian(eocd.Slice(12, 4));
        var centralOffset = BinaryPrimitives.ReadUInt32LittleEndian(eocd.Slice(16, 4));
        if (entryCount == ushort.MaxValue || centralSize == uint.MaxValue || centralOffset == uint.MaxValue)
        {
            throw new PackageException("ZIP64 is not allowed");
        }

        var absoluteEocd = length - tailLength + eocdOffset;
        if (absoluteEocd >= 20)
        {
            stream.Seek(absoluteEocd - 20, SeekOrigin.Begin);
            var locator = new byte[4];
            stream.ReadExactly(locator);
            if (BinaryPrimitives.ReadUInt32LittleEndian(locator) == Zip64LocatorSignature)
            {
                throw new PackageException("ZIP64 is not allowed");
            }
        }

        stream.Position = 0;
    }

    private static int FindEocd(ReadOnlySpan<byte> tail)
    {
        for (var i = tail.Length - EocdMinSize; i >= 0; i--)
        {
            if (BinaryPrimitives.ReadUInt32LittleEndian(tail.Slice(i, 4)) == EocdSignature)
            {
                var commentLength = BinaryPrimitives.ReadUInt16LittleEndian(tail.Slice(i + 20, 2));
                if (i + EocdMinSize + commentLength == tail.Length)
                {
                    return i;
                }
            }
        }

        return -1;
    }
}
